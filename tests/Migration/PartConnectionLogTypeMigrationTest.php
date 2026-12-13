<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Tests\Migration;

use App\Entity\LogSystem\LogTargetType;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Part connections were logged with target type 24 before planned builds took that number. The migration moves their
 * entries to the new number, without taking those of planned builds, deciding by the order in which the part connections
 * and the planned builds came. It runs on the test database, whichever it is, and this test cleans up after itself.
 */
#[SkipDatabaseRollback]
final class PartConnectionLogTypeMigrationTest extends KernelTestCase
{
    private const VERSION = 'DoctrineMigrations\\Version20261213100000';
    private const OLD_TYPE = 24;
    private const CONNECTIONS_MIGRATION = 'DoctrineMigrations\\Version20261120110000';
    private const PLANNED_BUILDS_MIGRATION = 'DoctrineMigrations\\Version20261201120000';

    private Connection $db;
    /** @var array<string, list<int>> The rows this test made, by table */
    private array $made = ['log' => []];
    /** @var array<string, string> The times the two migrations really ran, to put back */
    private array $executedAt = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    protected function tearDown(): void
    {
        foreach ($this->executedAt as $version => $at) {
            $this->db->executeStatement('UPDATE migration_versions SET executed_at = ? WHERE version = ?', [$at, $version]);
        }
        //The connections go with their parts
        foreach ($this->made as $table => $ids) {
            if ($ids !== []) {
                $this->db->executeStatement('DELETE FROM '.$this->quote($table).' WHERE id IN ('.implode(', ', $ids).')');
            }
        }
        parent::tearDown();
    }

    private function quote(string $table): string
    {
        return $this->db->getDatabasePlatform()->quoteSingleIdentifier($table);
    }

    /** Runs the migration again: down, which changes nothing, then up. */
    private function rerunMigration(): void
    {
        foreach (['down', 'up'] as $direction) {
            //Doctrine Migrations runs once per kernel, so each run gets a new one
            self::ensureKernelShutdown();
            self::bootKernel();
            $application = new Application(self::$kernel);
            $application->setAutoExit(false);
            $output = new BufferedOutput();
            $code = $application->run(new ArrayInput([
                'command' => 'doctrine:migrations:execute',
                'versions' => [self::VERSION],
                '--'.$direction => true,
                '--no-interaction' => true,
            ]), $output);
            $this->assertSame(0, $code, $output->fetch());
        }
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->db = self::getContainer()->get('doctrine.dbal.default_connection');
    }

    /** Inserts a row in SQL, with a value for each required column, so that no entity or log entry is made. */
    private function insertRow(string $table, array $values): int
    {
        foreach ($this->db->createSchemaManager()->introspectTable($table)->getColumns() as $column) {
            $columnName = $column->getName();
            if (isset($values[$columnName]) || !$column->getNotnull() || $column->getDefault() !== null || $column->getAutoincrement() || $columnName === 'id') {
                continue;
            }
            $type = strtolower((new \ReflectionClass($column->getType()))->getShortName());
            $values[$columnName] = match (true) {
                str_contains($type, 'date') => '2020-01-02 03:04:05',
                str_contains($type, 'json') => '{}',
                str_contains($type, 'int'), str_contains($type, 'float'), str_contains($type, 'decimal'), str_contains($type, 'bool') => 0,
                default => '',
            };
        }
        $quoted = [];
        foreach ($values as $columnName => $value) {
            $quoted[$this->db->quoteSingleIdentifier($columnName)] = $value;
        }
        $this->db->insert($this->quote($table), $quoted);
        $id = (int) $this->db->fetchOne('SELECT MAX(id) FROM '.$this->quote($table));
        if (isset($this->made[$table])) {
            $this->made[$table][] = $id;
        }

        return $id;
    }

    /** Pretends that the part connections and the planned builds came at these times */
    private function migrationsRanAt(string $connections, string $plannedBuilds): void
    {
        foreach ([self::CONNECTIONS_MIGRATION => $connections, self::PLANNED_BUILDS_MIGRATION => $plannedBuilds] as $version => $at) {
            $this->executedAt[$version] ??= (string) $this->db->fetchOne('SELECT executed_at FROM migration_versions WHERE version = ?', [$version]);
            $this->assertSame(1, $this->db->executeStatement('UPDATE migration_versions SET executed_at = ? WHERE version = ?', [$at, $version]));
        }
    }

    /** @return int The ID of a new log entry with the old type, about a target that no longer exists */
    private function insertEntry(string $datetime, int $targetId = 987654): int
    {
        return $this->insertRow('log', ['target_type' => self::OLD_TYPE, 'target_id' => $targetId, 'datetime' => $datetime, 'username' => 'migration test']);
    }

    private function typeOf(int $entry): int
    {
        return (int) $this->db->fetchOne('SELECT target_type FROM '.$this->quote('log').' WHERE id = ?', [$entry]);
    }

    public function testWhereThePartConnectionsCameFirstTheirEarlierEntriesMove(): void
    {
        $this->migrationsRanAt('2026-11-05 20:00:00', '2026-12-13 18:00:00');
        $ofConnection = $this->insertEntry('2026-11-20 10:00:00');
        $ofLaterPlannedBuild = $this->insertEntry('2026-12-14 09:00:00');

        $this->rerunMigration();

        $this->assertSame(LogTargetType::PART_CONNECTION->value, $this->typeOf($ofConnection), 'Also of a connection deleted since');
        $this->assertSame(LogTargetType::PLANNED_BUILD->value, $this->typeOf($ofLaterPlannedBuild), 'Logged after the planned builds came');
    }

    public function testWhereThePlannedBuildsCameFirstNothingMoves(): void
    {
        //A database of upstream's 2.22.0 that took up meta parts later, its planned builds deleted since
        $this->migrationsRanAt('2026-12-20 10:00:00', '2026-12-05 10:00:00');
        $this->assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM planned_builds'), 'The test database has no planned builds');
        $ofDeletedPlannedBuild = $this->insertEntry('2026-12-10 10:00:00');

        $this->rerunMigration();

        $this->assertSame(LogTargetType::PLANNED_BUILD->value, $this->typeOf($ofDeletedPlannedBuild));
    }
}
