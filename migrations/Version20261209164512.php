<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Cache pools and locks moved to Valkey: their tables go. Cache data only, and no lock may be
 * held while it runs (no running turn).
 */
final class Version20261209164512 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cache pools and locks in Valkey: cache_items and lock_keys dropped';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE cache_items');
        $this->addSql('DROP TABLE lock_keys');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE cache_items (item_id VARCHAR(255) NOT NULL, item_data BYTEA NOT NULL, item_lifetime INT DEFAULT NULL, item_time INT NOT NULL, PRIMARY KEY (item_id))');
        $this->addSql('CREATE TABLE lock_keys (key_id VARCHAR(64) NOT NULL, key_token VARCHAR(44) NOT NULL, key_expiration INT NOT NULL, PRIMARY KEY (key_id))');
    }
}
