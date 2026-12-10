<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Stores the editable name, email and phone number shown on each office profile.
 */
final class Version20261127083103 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.profile_details';
    }

    public function up(Schema $schema): void
    {
        // MySQL 8.0 does not allow a literal default on JSON columns, so backfill then make it required.
        $this->addSql('ALTER TABLE `user` ADD profile_details JSON DEFAULT NULL');
        $this->addSql("UPDATE `user` SET profile_details = '[]'");
        $this->addSql('ALTER TABLE `user` MODIFY profile_details JSON NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP profile_details');
    }
}
