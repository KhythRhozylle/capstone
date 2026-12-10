<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the product approval workflow to marketplace listings.
 *
 * Listings that already exist were public before approval was introduced, so they
 * are kept visible as "approved". Only listings submitted from now on start as
 * "pending" (set by the application; the column has no default afterwards).
 */
final class Version20261126000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add approval status, rejection reason and reviewer to marketplace_product; keep existing listings approved';
    }

    public function up(Schema $schema): void
    {
        // The temporary DEFAULT backfills every existing row as approved, then is removed.
        $this->addSql("ALTER TABLE marketplace_product ADD status VARCHAR(20) DEFAULT 'approved' NOT NULL, ADD rejection_reason LONGTEXT DEFAULT NULL, ADD reviewed_at DATETIME DEFAULT NULL, ADD reviewed_by_id INT DEFAULT NULL");
        $this->addSql('ALTER TABLE marketplace_product ALTER status DROP DEFAULT');
        $this->addSql('ALTER TABLE marketplace_product ADD CONSTRAINT FK_37ACD7B1FC6B21F1 FOREIGN KEY (reviewed_by_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX marketplace_status_idx ON marketplace_product (status, created_at)');
        $this->addSql('CREATE INDEX IDX_37ACD7B1FC6B21F1 ON marketplace_product (reviewed_by_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE marketplace_product DROP FOREIGN KEY FK_37ACD7B1FC6B21F1');
        $this->addSql('DROP INDEX IDX_37ACD7B1FC6B21F1 ON marketplace_product');
        $this->addSql('DROP INDEX marketplace_status_idx ON marketplace_product');
        $this->addSql('ALTER TABLE marketplace_product DROP status, DROP rejection_reason, DROP reviewed_at, DROP reviewed_by_id');
    }
}
