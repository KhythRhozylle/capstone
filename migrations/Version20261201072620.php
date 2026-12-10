<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * User Management: account status, temporary-password flag and creation details on user, an append-only
 * account audit log, and administrator access for the shared VPSAS office account (Cesar, Dianne and Mark).
 * Only adds columns and rows: every existing account stays, and stays active.
 */
final class Version20261201072620 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add account status, temporary-password flag and account audit log; make the VPSAS office account an administrator';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE account_audit_log (id INT AUTO_INCREMENT NOT NULL, occurred_at DATETIME NOT NULL, actor_id INT DEFAULT NULL, actor_name VARCHAR(180) NOT NULL, action VARCHAR(40) NOT NULL, target_id INT DEFAULT NULL, target_label VARCHAR(180) NOT NULL, summary VARCHAR(255) NOT NULL, changes JSON NOT NULL, ip_address VARCHAR(45) DEFAULT NULL, INDEX account_audit_target (target_id, occurred_at), INDEX account_audit_time (occurred_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE `user` ADD account_status VARCHAR(16) DEFAULT \'active\' NOT NULL, ADD status_reason VARCHAR(255) DEFAULT NULL, ADD must_change_password TINYINT DEFAULT 0 NOT NULL, ADD created_at DATETIME DEFAULT NULL, ADD created_by VARCHAR(180) DEFAULT NULL');

        // The account holding the Vice President role is the shared VPSAS office login; it becomes the administrator.
        $this->addSql("INSERT INTO account_audit_log (occurred_at, actor_id, actor_name, action, target_id, target_label, summary, changes, ip_address)
            SELECT NOW(), NULL, 'System (migration)', 'account.updated', u.id, CONCAT(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ' <', u.email, '>'),
                   'Administrator access given to the VPSAS office account.', JSON_OBJECT('administrator', JSON_ARRAY('No', 'Yes')), NULL
            FROM `user` u WHERE JSON_CONTAINS(u.roles, '\"ROLE_VPSAS\"') AND NOT JSON_CONTAINS(u.roles, '\"ROLE_ADMIN\"')");
        $this->addSql("UPDATE `user` SET roles = JSON_ARRAY_APPEND(roles, '$', 'ROLE_ADMIN') WHERE JSON_CONTAINS(roles, '\"ROLE_VPSAS\"') AND NOT JSON_CONTAINS(roles, '\"ROLE_ADMIN\"')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE `user` SET roles = JSON_REMOVE(roles, JSON_UNQUOTE(JSON_SEARCH(roles, 'one', 'ROLE_ADMIN'))) WHERE JSON_CONTAINS(roles, '\"ROLE_ADMIN\"')");
        $this->addSql('DROP TABLE account_audit_log');
        $this->addSql('ALTER TABLE `user` DROP account_status, DROP status_reason, DROP must_change_password, DROP created_at, DROP created_by');
    }
}
