<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deleted register columns are kept (hidden) so Undo can restore them with their values.
 */
final class Version20261127150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add office_document_column.deleted_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE office_document_column ADD deleted_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE office_document_column DROP deleted_at');
    }
}
