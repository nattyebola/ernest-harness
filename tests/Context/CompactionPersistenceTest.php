<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\ConversationCompactor;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The summary lives in the metadata: it must survive a round trip through the real store (PostgreSQL, jsonb).
 */
final class CompactionPersistenceTest extends KernelTestCase
{
    public function testStoreKeepsFullHistoryAndCompactionMetadata(): void
    {
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->setup();

        $conversation = new MessageBag(
            Message::ofUser('Bonjour'),
            Message::ofAssistant('Salut !'),
        );
        $store->save($conversation);

        // Same messages + summary in metadata: this is what /compact does.
        $conversation->getMetadata()->add(ConversationCompactor::METADATA_KEY, ['summary' => '- salutations', 'covered' => 2]);
        $store->save($conversation);

        $reloaded = $store->load($conversation->getId());
        self::assertCount(2, $reloaded, 'The full history is kept.');
        // Equals, not Same: jsonb hands an object's keys back in its own order (read by name, never by position).
        self::assertEquals(['summary' => '- salutations', 'covered' => 2], $reloaded->getMetadata()->get(ConversationCompactor::METADATA_KEY));
    }
}
