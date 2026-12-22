<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222133321 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Eval series: the additional instructions, frozen apart from the system prompts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE eval_series ADD additions JSON DEFAULT \'{}\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE eval_series DROP additions');
    }
}
