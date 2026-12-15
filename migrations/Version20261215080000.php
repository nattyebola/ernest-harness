<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turns: one queued or running per conversation, the question\'s choice answers and attachments on the row';
    }

    public function up(Schema $schema): void
    {
        // The surplus turns of a conversation end first, or the index could not be created: the one a worker started is
        // kept, else the oldest. Their messages are skipped by the worker (no longer queued).
        $this->addSql(<<<'SQL'
            UPDATE turn SET status = 'failed', failure = 'failed', finished_at = NOW() WHERE id IN (
                SELECT id FROM (
                    SELECT id, ROW_NUMBER() OVER (
                        PARTITION BY conversation_id
                        ORDER BY (stored_before IS NOT NULL) DESC, (status = 'running') DESC, queued_at, id
                    ) AS place FROM turn WHERE status IN ('queued', 'running')
                ) active WHERE place > 1
            )
            SQL);
        $this->addSql('ALTER TABLE turn DROP failure_question');
        $this->addSql('ALTER TABLE turn ADD answers JSON DEFAULT NULL');
        $this->addSql("ALTER TABLE turn ADD attachments JSON DEFAULT '[]' NOT NULL");
        $this->addSql("CREATE UNIQUE INDEX turn_one_active ON turn (conversation_id) WHERE (((status)::text = 'queued'::text) OR ((status)::text = 'running'::text))");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX turn_one_active');
        $this->addSql('ALTER TABLE turn DROP answers');
        $this->addSql('ALTER TABLE turn DROP attachments');
        $this->addSql('ALTER TABLE turn ADD failure_question TEXT DEFAULT NULL');
    }
}
