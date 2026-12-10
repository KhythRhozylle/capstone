<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Document register pages (tabs). Every office record and custom column now belongs to a sheet.
 *
 * Existing data is kept: each office that already has records or columns gets an UNCATEGORIZED sheet
 * holding all of them (their real category cannot be known), plus the starter sheets. No row is deleted.
 * Offices without data get their starter sheets the first time they open Document Monitoring.
 */
final class Version20261129152028 extends AbstractMigration
{
    private const STARTER_SHEETS = ['CORRESPONDENCE', 'OIC TRANSACTIONS', 'OFF-CAMPUS / ORGANIZATION RENEWAL', 'PURCHASE REQUEST', 'PURCHASE ORDER', 'CHECKS / LDDAP', 'DV / ORS'];

    public function getDescription(): string
    {
        return 'Add office_document_sheet (register tabs) and file existing office records and columns under an UNCATEGORIZED sheet';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE office_document_sheet (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(80) NOT NULL, position INT DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, unit_id INT NOT NULL, UNIQUE INDEX office_document_sheet_name (unit_id, name), INDEX IDX_AAD7EB35F8BD700D (unit_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE office_document_sheet ADD CONSTRAINT FK_AAD7EB35F8BD700D FOREIGN KEY (unit_id) REFERENCES sas_unit (id)');

        // Nullable first so existing rows can be assigned before the constraint is enforced.
        $this->addSql('ALTER TABLE office_document_record ADD sheet_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE office_document_column ADD sheet_id INT DEFAULT NULL');

        $officesWithData = 'SELECT unit_id FROM office_document_record UNION SELECT unit_id FROM office_document_column';
        $this->addSql("INSERT INTO office_document_sheet (unit_id, name, position, created_at) SELECT o.unit_id, 'UNCATEGORIZED', 0, NOW() FROM ($officesWithData) o");
        $starters = implode(' UNION ALL ', array_map(static fn (string $name, int $index): string => sprintf("SELECT '%s' AS name, %d AS position", $name, $index + 1), self::STARTER_SHEETS, array_keys(self::STARTER_SHEETS)));
        $this->addSql("INSERT INTO office_document_sheet (unit_id, name, position, created_at) SELECT o.unit_id, d.name, d.position, NOW() FROM ($officesWithData) o CROSS JOIN ($starters) d");

        $this->addSql("UPDATE office_document_record r JOIN office_document_sheet s ON s.unit_id = r.unit_id AND s.name = 'UNCATEGORIZED' SET r.sheet_id = s.id");
        $this->addSql("UPDATE office_document_column c JOIN office_document_sheet s ON s.unit_id = c.unit_id AND s.name = 'UNCATEGORIZED' SET c.sheet_id = s.id");

        $this->addSql('ALTER TABLE office_document_record MODIFY sheet_id INT NOT NULL');
        $this->addSql('ALTER TABLE office_document_record ADD CONSTRAINT FK_83AE339C8B1206A5 FOREIGN KEY (sheet_id) REFERENCES office_document_sheet (id)');
        $this->addSql('CREATE INDEX IDX_83AE339C8B1206A5 ON office_document_record (sheet_id)');

        $this->addSql('DROP INDEX office_document_column_label ON office_document_column');
        $this->addSql('ALTER TABLE office_document_column MODIFY sheet_id INT NOT NULL');
        $this->addSql('ALTER TABLE office_document_column ADD CONSTRAINT FK_65C92B738B1206A5 FOREIGN KEY (sheet_id) REFERENCES office_document_sheet (id)');
        $this->addSql('CREATE UNIQUE INDEX office_document_column_sheet_label ON office_document_column (sheet_id, label)');
        $this->addSql('CREATE INDEX IDX_65C92B738B1206A5 ON office_document_column (sheet_id)');
    }

    public function down(Schema $schema): void
    {
        // Records and columns stay; only their sheet assignment is dropped. Restoring the per-office unique
        // column name fails if two sheets of one office use the same column name, which keeps data from being merged.
        $this->addSql('ALTER TABLE office_document_column DROP FOREIGN KEY FK_65C92B738B1206A5');
        $this->addSql('DROP INDEX office_document_column_sheet_label ON office_document_column');
        $this->addSql('DROP INDEX IDX_65C92B738B1206A5 ON office_document_column');
        $this->addSql('ALTER TABLE office_document_column DROP sheet_id');
        $this->addSql('CREATE UNIQUE INDEX office_document_column_label ON office_document_column (unit_id, label)');
        $this->addSql('ALTER TABLE office_document_record DROP FOREIGN KEY FK_83AE339C8B1206A5');
        $this->addSql('DROP INDEX IDX_83AE339C8B1206A5 ON office_document_record');
        $this->addSql('ALTER TABLE office_document_record DROP sheet_id');
        $this->addSql('ALTER TABLE office_document_sheet DROP FOREIGN KEY FK_AAD7EB35F8BD700D');
        $this->addSql('DROP TABLE office_document_sheet');
    }
}
