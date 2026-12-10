<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Register pages can be given one of a fixed set of tab colours.
 */
final class Version20261129155331 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add office_document_sheet.color (optional tab colour)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE office_document_sheet ADD color VARCHAR(7) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE office_document_sheet DROP color');
    }
}
