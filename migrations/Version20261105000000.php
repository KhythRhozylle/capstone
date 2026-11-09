<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Removes the walk-in queue and the QR verification token of document requests.
 */
final class Version20261105000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop queue_ticket and document_request.verification_token';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE queue_ticket DROP FOREIGN KEY FK_AD41876AAF5D55E1');
        $this->addSql('ALTER TABLE queue_ticket DROP FOREIGN KEY FK_AD41876AF8BD700D');
        $this->addSql('ALTER TABLE queue_ticket DROP FOREIGN KEY FK_AD41876ACB944F1A');
        $this->addSql('DROP TABLE queue_ticket');
        $this->addSql('DROP INDEX UNIQ_9FF82943C1CC006B ON document_request');
        $this->addSql('ALTER TABLE document_request DROP verification_token');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE document_request ADD verification_token VARCHAR(64) DEFAULT NULL');
        $this->addSql('UPDATE document_request SET verification_token = SUBSTRING(CONCAT(MD5(id), MD5(reference_code)), 1, 32)');
        $this->addSql('ALTER TABLE document_request MODIFY verification_token VARCHAR(64) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_9FF82943C1CC006B ON document_request (verification_token)');
        $this->addSql('CREATE TABLE queue_ticket (id INT AUTO_INCREMENT NOT NULL, display_name VARCHAR(180) NOT NULL, number INT NOT NULL, status VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, called_at DATETIME DEFAULT NULL, campus_id INT NOT NULL, unit_id INT NOT NULL, student_id INT DEFAULT NULL, INDEX IDX_AD41876AAF5D55E1 (campus_id), INDEX IDX_AD41876AF8BD700D (unit_id), INDEX IDX_AD41876ACB944F1A (student_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE queue_ticket ADD CONSTRAINT FK_AD41876AAF5D55E1 FOREIGN KEY (campus_id) REFERENCES campus (id)');
        $this->addSql('ALTER TABLE queue_ticket ADD CONSTRAINT FK_AD41876AF8BD700D FOREIGN KEY (unit_id) REFERENCES sas_unit (id)');
        $this->addSql('ALTER TABLE queue_ticket ADD CONSTRAINT FK_AD41876ACB944F1A FOREIGN KEY (student_id) REFERENCES `user` (id)');
    }
}
