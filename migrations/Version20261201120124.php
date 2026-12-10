<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261201120124 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Client satisfaction feedback: answers to the satisfaction questions, calculated score and respondent type';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE feedback ADD answers JSON DEFAULT NULL, ADD score DOUBLE PRECISION DEFAULT NULL, ADD respondent_type VARCHAR(20) DEFAULT NULL');
        $this->addSql('CREATE INDEX feedback_unit_time ON feedback (unit_id, created_at)');
        // Until now only students could send feedback; their single rating stays as it is.
        $this->addSql("UPDATE feedback SET respondent_type = 'student' WHERE respondent_type IS NULL");
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX feedback_unit_time ON feedback');
        $this->addSql('ALTER TABLE feedback DROP answers, DROP score, DROP respondent_type');
    }
}
