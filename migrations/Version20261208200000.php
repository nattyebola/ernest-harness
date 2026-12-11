<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Full-text search in one's conversations: a generated tsvector column on the message store's table, kept up to date by
 * PostgreSQL at each write, and its GIN index.
 *
 * Written by hand: Doctrine knows neither text search configurations, nor SQL functions, nor generated columns
 * (ConversationStoreSchemaListener declares the column and the index so that a diff leaves them alone).
 *
 * What is indexed: the questions and the agent's texts, without their fenced blocks; never command outputs
 * (ToolCallMessage), the harness's retries (harness_guard) and failure notes (harness_failure), summaries (in the
 * history's metadata) nor the system prompt. Stems and accents in the conversation's language (metadata.locale):
 * "eleve" finds "élève", "dessiner" finds "dessiné". Changing what is indexed = a new migration that replaces
 * harness_search_text() and recomputes the column (ALTER COLUMN search SET EXPRESSION).
 */
final class Version20261208200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Full-text search in conversations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE EXTENSION IF NOT EXISTS unaccent');
        // unaccent before the stemmer, for the words with letters outside ASCII (asciiword needs none).
        $this->addSql('CREATE TEXT SEARCH CONFIGURATION harness_fr (COPY = french)');
        $this->addSql('ALTER TEXT SEARCH CONFIGURATION harness_fr ALTER MAPPING FOR hword, hword_part, word WITH unaccent, french_stem');
        $this->addSql('CREATE TEXT SEARCH CONFIGURATION harness_en (COPY = english)');
        $this->addSql('ALTER TEXT SEARCH CONFIGURATION harness_en ALTER MAPPING FOR hword, hword_part, word WITH unaccent, english_stem');

        // Bodies in standard SQL: PostgreSQL records what they depend on (configurations, functions), so pg_dump
        // restores them in order. IMMUTABLE: a generated column accepts nothing else.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION harness_search_config(history jsonb) RETURNS regconfig
                LANGUAGE sql IMMUTABLE PARALLEL SAFE
                RETURN CASE WHEN history->'metadata'->>'locale' LIKE 'fr%' THEN 'harness_fr'::regconfig ELSE 'harness_en'::regconfig END
            SQL);
        // The searchable text of one message, null for what is never indexed. jsonb_exists_any() rather than the ?|
        // operator, which PDO would take for a parameter. A fenced block goes from its ``` to the
        // next ``` (or the end): the RE is non-greedy as a whole, its first quantifier being so.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION harness_search_text(message jsonb) RETURNS text
                LANGUAGE sql IMMUTABLE PARALLEL SAFE
                RETURN CASE
                    WHEN message->>'type' IN ('Symfony\AI\Platform\Message\UserMessage', 'Symfony\AI\Platform\Message\AssistantMessage')
                        AND NOT coalesce(jsonb_exists_any(message->'metadata', ARRAY['harness_guard', 'harness_failure']), false)
                    THEN regexp_replace(coalesce(message->>'content', ''), '```.*?(```|$)', ' ', 'g')
                END
            SQL);
        // The latest 200 000 characters only: a tsvector holds 1 MB at most, and going over it would make the store's
        // write fail, hence the turn (debt C1).
        $this->addSql(<<<'SQL'
            CREATE FUNCTION harness_search_vector(history jsonb) RETURNS tsvector
                LANGUAGE sql IMMUTABLE PARALLEL SAFE
                RETURN to_tsvector(harness_search_config(history), right(coalesce(
                    (SELECT string_agg(harness_search_text(m), E'\n' ORDER BY i) FROM jsonb_array_elements(history->'messages') WITH ORDINALITY AS e(m, i)),
                    ''), 200000))
            SQL);
        $this->addSql('ALTER TABLE ai_conversations ADD search tsvector GENERATED ALWAYS AS (harness_search_vector(messages)) STORED');
        $this->addSql('CREATE INDEX ai_conversations_search ON ai_conversations USING GIN (search)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX ai_conversations_search');
        $this->addSql('ALTER TABLE ai_conversations DROP search');
        $this->addSql('DROP FUNCTION harness_search_vector(jsonb)');
        $this->addSql('DROP FUNCTION harness_search_text(jsonb)');
        $this->addSql('DROP FUNCTION harness_search_config(jsonb)');
        $this->addSql('DROP TEXT SEARCH CONFIGURATION harness_en');
        $this->addSql('DROP TEXT SEARCH CONFIGURATION harness_fr');
        $this->addSql('DROP EXTENSION IF EXISTS unaccent');
    }
}
