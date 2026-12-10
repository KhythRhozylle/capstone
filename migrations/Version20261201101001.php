<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201101001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Activity logs: role and office at the time on system entries; office, category, record and before/after values on workspace entries';
    }

    public function up(Schema $schema): void
    {
        // Only adds nullable columns: existing entries keep working and stay in each person's own log.
        $this->addSql('ALTER TABLE account_audit_log ADD actor_role VARCHAR(120) DEFAULT NULL, ADD actor_office VARCHAR(180) DEFAULT NULL');
        $this->addSql('ALTER TABLE office_activity ADD category VARCHAR(20) DEFAULT NULL, ADD unit_id INT DEFAULT NULL, ADD office_name VARCHAR(180) DEFAULT NULL, ADD directorate VARCHAR(20) DEFAULT NULL, ADD actor_role VARCHAR(120) DEFAULT NULL, ADD subject_type VARCHAR(60) DEFAULT NULL, ADD subject_id INT DEFAULT NULL, ADD summary VARCHAR(255) DEFAULT NULL, ADD changes JSON DEFAULT NULL');
        $this->addSql('CREATE INDEX office_activity_unit ON office_activity (unit_id, category, occurred_at)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE account_audit_log DROP actor_role, DROP actor_office');
        $this->addSql('DROP INDEX office_activity_unit ON office_activity');
        $this->addSql('ALTER TABLE office_activity DROP category, DROP unit_id, DROP office_name, DROP directorate, DROP actor_role, DROP subject_type, DROP subject_id, DROP summary, DROP changes');
    }
}
