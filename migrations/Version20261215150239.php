<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215150239 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'System prompt: the additional instructions, one text per language';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE system_prompt_setting ADD additions JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE system_prompt_setting DROP additions');
    }
}
