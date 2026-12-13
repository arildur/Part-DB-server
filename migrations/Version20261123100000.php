<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261123100000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add the price method and the user value of the price to parts.';
    }

    private function warnAboutPriceMethods(): void
    {
        $table = $this->connection->getDatabasePlatform()->quoteSingleIdentifier('parts');
        $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.$table." WHERE price_method <> 'system_default' OR price_user_value IS NOT NULL");
        $this->warnIf($count > 0, sprintf('%d parts have a price method other than system default or a user value for their price. These are lost.', $count));
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql("ALTER TABLE `parts` ADD price_method VARCHAR(32) DEFAULT 'system_default' NOT NULL, ADD price_user_value NUMERIC(11, 5) DEFAULT NULL, ADD price_user_currency_id INT DEFAULT NULL");
        $this->addSql('ALTER TABLE `parts` ADD CONSTRAINT FK_6940A7FE6244553C FOREIGN KEY (price_user_currency_id) REFERENCES currencies (id)');
        $this->addSql('CREATE INDEX IDX_6940A7FE6244553C ON `parts` (price_user_currency_id)');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->warnAboutPriceMethods();
        $this->addSql('ALTER TABLE `parts` DROP FOREIGN KEY FK_6940A7FE6244553C');
        $this->addSql('DROP INDEX IDX_6940A7FE6244553C ON `parts`');
        $this->addSql('ALTER TABLE `parts` DROP COLUMN price_method, DROP COLUMN price_user_value, DROP COLUMN price_user_currency_id');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql("ALTER TABLE \"parts\" ADD COLUMN price_method VARCHAR(32) DEFAULT 'system_default' NOT NULL");
        $this->addSql('ALTER TABLE "parts" ADD COLUMN price_user_value NUMERIC(11, 5) DEFAULT NULL');
        $this->addSql('ALTER TABLE "parts" ADD COLUMN price_user_currency_id INTEGER DEFAULT NULL CONSTRAINT FK_6940A7FE6244553C REFERENCES currencies (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('CREATE INDEX IDX_6940A7FE6244553C ON "parts" (price_user_currency_id)');
    }

    /**
     * SQLite can not drop a column with a foreign key, so the table of parts is built again without the price columns.
     * The statements come from Doctrine's comparison of the table as it is now, not from a fixed list of columns, as
     * migrations after this one change the table too (e.g. the tags moved to a table of their own).
     */
    public function sqLiteDown(Schema $schema): void
    {
        $this->warnAboutPriceMethods();
        $schemaManager = $this->connection->createSchemaManager();
        $current = $schemaManager->introspectTableByUnquotedName('parts');
        $without = clone $current;
        //By column, as SQLite may not give the names Doctrine gave them
        foreach ($current->getForeignKeys() as $name => $foreignKey) {
            if (array_map('strtolower', $foreignKey->getLocalColumns()) === ['price_user_currency_id']) {
                $without->removeForeignKey($name);
            }
        }
        foreach ($current->getIndexes() as $name => $index) {
            if (array_map('strtolower', $index->getColumns()) === ['price_user_currency_id']) {
                $without->dropIndex($name);
            }
        }
        foreach (['price_method', 'price_user_value', 'price_user_currency_id'] as $column) {
            $without->dropColumn($column);
        }
        $diff = $schemaManager->createComparator()->compareTables($current, $without);
        foreach ($this->connection->getDatabasePlatform()->getAlterTableSQL($diff) as $sql) {
            $this->addSql($sql);
        }
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql("ALTER TABLE \"parts\" ADD price_method VARCHAR(32) DEFAULT 'system_default' NOT NULL");
        $this->addSql('ALTER TABLE "parts" ADD price_user_value NUMERIC(11, 5) DEFAULT NULL');
        $this->addSql('ALTER TABLE "parts" ADD price_user_currency_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE "parts" ADD CONSTRAINT FK_6940A7FE6244553C FOREIGN KEY (price_user_currency_id) REFERENCES currencies (id) NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_6940A7FE6244553C ON "parts" (price_user_currency_id)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->warnAboutPriceMethods();
        $this->addSql('ALTER TABLE "parts" DROP CONSTRAINT FK_6940A7FE6244553C');
        $this->addSql('DROP INDEX IDX_6940A7FE6244553C');
        $this->addSql('ALTER TABLE "parts" DROP COLUMN price_method');
        $this->addSql('ALTER TABLE "parts" DROP COLUMN price_user_value');
        $this->addSql('ALTER TABLE "parts" DROP COLUMN price_user_currency_id');
    }
}
