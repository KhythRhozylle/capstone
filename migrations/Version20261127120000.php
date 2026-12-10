<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Typed, positioned custom columns for the office document register.
 * Existing columns stay plain text and keep their current order.
 */
final class Version20261127120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add type, options and after_key to office_document_column';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE office_document_column ADD type VARCHAR(16) DEFAULT 'text' NOT NULL, ADD after_key VARCHAR(40) DEFAULT NULL, ADD options JSON DEFAULT NULL");
        $this->addSql("UPDATE office_document_column SET options = '[]'");
        $this->addSql('ALTER TABLE office_document_column MODIFY options JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE office_document_column DROP type, DROP after_key, DROP options');
    }
}
