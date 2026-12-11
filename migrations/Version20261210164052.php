<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261210164052 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Model calls: size as sent (characters, attachment estimate), to learn each model\'s characters per token';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE model_call ADD sent_chars INT DEFAULT NULL');
        $this->addSql('ALTER TABLE model_call ADD attachment_tokens INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE model_call DROP sent_chars');
        $this->addSql('ALTER TABLE model_call DROP attachment_tokens');
    }
}
