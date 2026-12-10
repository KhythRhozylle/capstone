<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Records when each account last signed in (shown in the VPSAS student directory).
 * Existing accounts start without a recorded sign-in; it is filled on their next login.
 */
final class Version20261126010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add user.last_login_at';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD last_login_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` DROP last_login_at');
    }
}
