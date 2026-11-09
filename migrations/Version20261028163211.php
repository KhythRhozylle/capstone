<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261028163211 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE office_document_status (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(40) NOT NULL, label VARCHAR(80) NOT NULL, color VARCHAR(7) NOT NULL, releasing TINYINT DEFAULT 0 NOT NULL, UNIQUE INDEX UNIQ_639AC91177153098 (code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql("INSERT INTO office_document_status (code, label, color, releasing) VALUES ('pending', 'Pending', '#fce5cd', 0), ('approved', 'Approved', '#0b8043', 0), ('for_releasing', 'For releasing', '#b10202', 0), ('released', 'Released', '#ffe599', 1)");
        $this->addSql('ALTER TABLE office_document_record ADD status_id INT DEFAULT NULL');
        $this->addSql('UPDATE office_document_record r INNER JOIN office_document_status s ON s.code = r.status SET r.status_id = s.id');
        $this->addSql('ALTER TABLE office_document_record MODIFY status_id INT NOT NULL, DROP status');
        $this->addSql('ALTER TABLE office_document_record ADD CONSTRAINT FK_83AE339C6BF700BD FOREIGN KEY (status_id) REFERENCES office_document_status (id)');
        $this->addSql('CREATE INDEX IDX_83AE339C6BF700BD ON office_document_record (status_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE office_document_status');
        $this->addSql('ALTER TABLE office_document_record DROP FOREIGN KEY FK_83AE339C6BF700BD');
        $this->addSql('DROP INDEX IDX_83AE339C6BF700BD ON office_document_record');
        $this->addSql('ALTER TABLE office_document_record ADD status VARCHAR(255) NOT NULL, DROP status_id');
    }
}
