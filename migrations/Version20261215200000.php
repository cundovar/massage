<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store draft, published and archived versions of the GrapesJS project';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE massage_site_builder_version (id INT AUTO_INCREMENT NOT NULL, status VARCHAR(16) NOT NULL, label VARCHAR(160) DEFAULT NULL, author VARCHAR(180) NOT NULL, source VARCHAR(16) NOT NULL, project LONGTEXT NOT NULL, exports LONGTEXT NOT NULL, page_ids JSON NOT NULL, base_updated_at VARCHAR(40) DEFAULT NULL, preview_token VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, published_at DATETIME DEFAULT NULL, INDEX idx_site_builder_version_status (status), UNIQUE INDEX uniq_site_builder_version_preview_token (preview_token), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE massage_site_builder_version');
    }
}
