<?php

declare(strict_types=1);

namespace App\Chat;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;

use function Symfony\Component\String\u;

/**
 * Full-text search in one account's conversations.
 *
 * PostgreSQL does the work: the generated column ai_conversations.search (migration Version20261208200000) holds the
 * questions and the agent's texts in the conversation's language, stems and accents removed; the query is read with
 * websearch_to_tsquery (words, "a phrase", -excluded, or) in both languages, so that a conversation in English is found
 * by an account now in French. The word being typed (the last one, not followed by a space) is a prefix: "marca" finds
 * "marcassin", as a search while typing should (prefix()). Results are ranked by ts_rank, a word of the title weighing
 * more than one of the messages; for each, the message that matches best (latest first among equals), and an excerpt of
 * it by ts_headline. Always the given account's conversations only.
 */
final readonly class ConversationSearch
{
    /** The generated tsvector column and its GIN index (ConversationStoreSchemaListener declares them to Doctrine). */
    public const string COLUMN = 'search';
    public const string INDEX = 'ai_conversations_search';

    public const int MAX_RESULTS = 20;

    /** Longer queries are cut: nobody types more, and websearch_to_tsquery has nothing to gain from it. */
    public const int MAX_LENGTH = 200;

    /**
     * Around each word found in an excerpt (private-use characters, never typed): ts_headline gives text, not HTML, so
     * the template escapes the text and marks the words itself (ConversationHit::excerptParts()).
     */
    public const string MARK_START = "\u{E000}";
    public const string MARK_END = "\u{E001}";

    /** A shorter word being typed stays a whole word: "ma" as a prefix would find nearly every conversation. */
    public const int MIN_PREFIX = 3;

    // :prefix is "<word>:*" or '' (an empty tsquery, which && leaves out): the words before it keep the syntax of
    // websearch_to_tsquery. Stemmed and unaccented like the index: "marca:*" becomes 'marc':*.
    private const string SQL = <<<'SQL'
        WITH q AS (
            SELECT (websearch_to_tsquery('harness_fr', :words) && to_tsquery('harness_fr', :prefix))
                || (websearch_to_tsquery('harness_en', :words) && to_tsquery('harness_en', :prefix)) AS query
        ),
        found AS (
            SELECT c.id, c.title, c.updated_at, a.messages,
                   setweight(to_tsvector(harness_search_config(coalesce(a.messages, '{}')), c.title), 'A') AS title_vector,
                   a.search
            FROM conversation c
            LEFT JOIN ai_conversations a ON a.id = c.id::text
            WHERE c.owner_id = :owner
        ),
        ranked AS (
            SELECT f.*, ts_rank(f.title_vector || setweight(coalesce(f.search, ''), 'D'), q.query) AS rank
            FROM found f, q
            WHERE f.title_vector @@ q.query OR f.search @@ q.query
            ORDER BY rank DESC, f.updated_at DESC
            LIMIT :limit
        )
        SELECT r.id, r.title, r.updated_at, passage.id AS message_id, passage.excerpt
        FROM ranked r
        CROSS JOIN q
        LEFT JOIN LATERAL (
            SELECT p.m->>'id' AS id,
                   regexp_replace(ts_headline(harness_search_config(r.messages), p.text, q.query, :headline), '\s+', ' ', 'g') AS excerpt
            FROM (
                SELECT e.m, e.i, harness_search_text(e.m) AS text
                FROM jsonb_array_elements(r.messages->'messages') WITH ORDINALITY AS e(m, i)
            ) p
            WHERE p.text IS NOT NULL AND to_tsvector(harness_search_config(r.messages), p.text) @@ q.query
            ORDER BY ts_rank(to_tsvector(harness_search_config(r.messages), p.text), q.query) DESC, p.i DESC
            LIMIT 1
        ) passage ON true
        ORDER BY r.rank DESC, r.updated_at DESC
        SQL;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @return list<ConversationHit> best first; none for a blank query
     */
    public function of(User $owner, string $query): array
    {
        // Typed by a person: symfony/string. Not trimmed at the end yet: a space there says that
        // the last word is finished.
        $query = u($query)->slice(0, self::MAX_LENGTH)->trimStart()->toString();
        if ('' === trim($query)) {
            return [];
        }
        [$words, $prefix] = $this->prefix($query);

        $rows = $this->connection->fetchAllAssociative(self::SQL, [
            'words' => $words,
            'prefix' => $prefix,
            'owner' => $owner->getId(),
            'limit' => self::MAX_RESULTS,
            'headline' => \sprintf('StartSel="%s", StopSel="%s", MaxWords=24, MinWords=10, ShortWord=2, MaxFragments=2, FragmentDelimiter=" … "', self::MARK_START, self::MARK_END),
        ], [
            'owner' => ParameterType::INTEGER,
            'limit' => ParameterType::INTEGER,
        ]);

        $date = Type::getType(Types::DATETIMETZ_IMMUTABLE);
        $platform = $this->connection->getDatabasePlatform();

        return array_map(static function (array $row) use ($date, $platform): ConversationHit {
            $updatedAt = $date->convertToPHPValue($row['updated_at'], $platform);
            \assert($updatedAt instanceof \DateTimeImmutable && \is_string($row['id']) && \is_string($row['title']));

            return new ConversationHit(
                $row['id'],
                $row['title'],
                $updatedAt,
                \is_string($row['message_id']) ? $row['message_id'] : null,
                \is_string($row['excerpt']) ? $row['excerpt'] : null,
            );
        }, $rows);
    }

    /**
     * The query cut into the words for websearch_to_tsquery and the word being typed as a to_tsquery prefix
     * ("<word>:*", or '' when there is none).
     *
     * The word being typed: the last one, right at the end (no space after it), letters then letters or digits only
     * (so nothing of to_tsquery's syntax reaches it), MIN_PREFIX characters at least, outside an open "phrase", not an
     * -exclusion nor a hyphenated word's end. An apostrophe before it is fine: "l'élé" types "élé".
     *
     * @return array{0: string, 1: string}
     */
    private function prefix(string $query): array
    {
        $match = u($query)->match('/^(.*?)(?<![\p{L}\p{N}"-])(\p{L}[\p{L}\p{N}]{'.(self::MIN_PREFIX - 1).',})$/su');
        $words = $match[1] ?? null;
        $word = $match[2] ?? null;
        if (!\is_string($words) || !\is_string($word) || 1 === substr_count($words, '"') % 2) {
            return [trim($query), ''];
        }

        return [trim($words), $word.':*'];
    }
}
