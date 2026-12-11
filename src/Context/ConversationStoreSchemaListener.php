<?php

declare(strict_types=1);

namespace App\Context;

use App\Chat\ConversationSearch;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Declares the Doctrine MessageStore table in the ORM schema, as Symfony does for Messenger.
 *
 * Without it, doctrine:migrations:diff does not know this table and suggests dropping it.
 * With it, its creation goes through a migration like the rest of the schema.
 * The definition must stay identical to DoctrineDbalMessageStore::addTableToSchema() (debt C0), with one change on
 * purpose: messages is jsonb, not text, for the full-text search (debt C1). The store writes and
 * reads a JSON string either way: PostgreSQL casts the parameter on the way in, hands text back on the way out.
 */
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final class ConversationStoreSchemaListener
{
    public const string TABLE = 'ai_conversations';

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        if ($schema->hasTable(self::TABLE)) {
            return;
        }

        $table = $schema->createTable(self::TABLE);
        $table->addColumn('id', Types::STRING, ['length' => 36, 'notnull' => true]);
        $table->addColumn('version', Types::STRING, ['length' => 36, 'notnull' => true]);
        $table->addColumn('messages', Types::JSONB, ['notnull' => true]);
        $table->addColumn('updated_at', Types::INTEGER, ['notnull' => true]);
        $table->setPrimaryKey(['id']);

        // Full-text search (migration Version20261208200000, written by hand): a generated tsvector column and its GIN
        // index. Declared only so that a diff leaves them alone: DBAL reads a tsvector as text and does not see the
        // index method, so this description matches what it introspects, not what creates them.
        $table->addColumn(ConversationSearch::COLUMN, Types::TEXT, ['notnull' => false]);
        $table->addIndex([ConversationSearch::COLUMN], ConversationSearch::INDEX);
    }
}
