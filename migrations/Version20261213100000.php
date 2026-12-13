<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261213100000 extends AbstractMultiPlatformMigration
{
    /** The log target type part connections had before planned builds took it */
    private const OLD_TYPE = 24;
    /** LogTargetType::PART_CONNECTION */
    private const NEW_TYPE = 28;

    public function getDescription(): string
    {
        return 'Move the log entries of part connections from target type 24, now used by planned builds, to 28.';
    }

    /** Creates the part_connections table, so part connections were logged from then on */
    private const CONNECTIONS_MIGRATION = 'DoctrineMigrations\\Version20261120110000';
    /** Upstream's migration creating planned builds, which took the log target type 24 */
    private const PLANNED_BUILDS_MIGRATION = 'DoctrineMigrations\\Version20261201120000';

    /**
     * Part connections were logged with target type 24 while the code had no planned builds. That was the case on a
     * database where the part connections came before the planned builds, and then only for the entries written before
     * the planned builds came. Where the planned builds came first, the code already logged part connections as 28, so
     * every entry of type 24 is a planned build and nothing is moved.
     */
    private function moveEntries(): void
    {
        $executed = $this->connection->fetchAllKeyValue('SELECT version, executed_at FROM migration_versions WHERE version IN (?, ?)',
            [self::CONNECTIONS_MIGRATION, self::PLANNED_BUILDS_MIGRATION]);
        $connections = $executed[self::CONNECTIONS_MIGRATION] ?? null;
        $plannedBuilds = $executed[self::PLANNED_BUILDS_MIGRATION] ?? null;
        //Both run before this one, so they lack only in a dry run, which then shows no statement
        if ($connections === null || $plannedBuilds === null
            || new \DateTimeImmutable((string) $connections) >= new \DateTimeImmutable((string) $plannedBuilds)) {
            return;
        }

        $this->addSql('UPDATE log SET target_type = ? WHERE target_type = ? AND datetime < ?',
            [self::NEW_TYPE, self::OLD_TYPE, (new \DateTimeImmutable((string) $plannedBuilds))->format('Y-m-d H:i:s')]);
    }

    /**
     * Intentionally does nothing: back on type 24, the moved entries would read as planned builds.
     */
    private function keepEntries(): void
    {
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->moveEntries();
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->keepEntries();
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->moveEntries();
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->keepEntries();
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->moveEntries();
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->keepEntries();
    }
}
