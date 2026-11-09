<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261028044015 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add marketplace listings and product-linked chat messages.';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE marketplace_product (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(160) NOT NULL, description LONGTEXT NOT NULL, price NUMERIC(10, 2) NOT NULL, category VARCHAR(40) NOT NULL, images JSON NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, seller_id INT NOT NULL, INDEX marketplace_newest_idx (created_at, id), INDEX marketplace_category_idx (category), INDEX IDX_37ACD7B18DE820D9 (seller_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE marketplace_product ADD CONSTRAINT FK_37ACD7B18DE820D9 FOREIGN KEY (seller_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE office_message ADD product_name VARCHAR(160) DEFAULT NULL, ADD marketplace_product_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE office_message ADD CONSTRAINT FK_C2E1533DB3C4ED3B FOREIGN KEY (marketplace_product_id) REFERENCES marketplace_product (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_C2E1533DB3C4ED3B ON office_message (marketplace_product_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE office_message DROP FOREIGN KEY FK_C2E1533DB3C4ED3B');
        $this->addSql('DROP INDEX IDX_C2E1533DB3C4ED3B ON office_message');
        $this->addSql('ALTER TABLE office_message DROP product_name, DROP marketplace_product_id');
        $this->addSql('ALTER TABLE marketplace_product DROP FOREIGN KEY FK_37ACD7B18DE820D9');
        $this->addSql('DROP TABLE marketplace_product');
    }
}
