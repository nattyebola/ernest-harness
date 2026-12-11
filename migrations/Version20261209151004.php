<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A turn's state in one table, conversation.pending_turn dropped. No turn may be queued or running while it
 * runs: their state is not carried over (no backward compatibility during development).
 */
final class Version20261209151004 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Turn table, conversation.pending_turn dropped';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE turn (status VARCHAR(16) NOT NULL, stored_before INT DEFAULT NULL, stop_requested VARCHAR(32) DEFAULT NULL, failure VARCHAR(32) DEFAULT NULL, failure_question TEXT DEFAULT NULL, queued_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, started_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, heartbeat_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, question TEXT NOT NULL, conversation_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX turn_status_queued_at ON turn (status, queued_at)');
        $this->addSql('CREATE INDEX turn_conversation_queued_at ON turn (conversation_id, queued_at)');
        $this->addSql('CREATE INDEX IDX_202015479AC0396 ON turn (conversation_id)');
        $this->addSql('ALTER TABLE turn ADD CONSTRAINT FK_202015479AC0396 FOREIGN KEY (conversation_id) REFERENCES conversation (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE conversation DROP pending_turn');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE turn DROP CONSTRAINT FK_202015479AC0396');
        $this->addSql('DROP TABLE turn');
        $this->addSql('ALTER TABLE conversation ADD pending_turn UUID DEFAULT NULL');
    }
}
