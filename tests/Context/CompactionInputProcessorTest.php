<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\CompactionInputProcessor;
use App\Context\ConversationCompactor;
use App\Tests\UsesConnectors;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The live gauge reads the store again before each model call: the conversation's model (hence its window)
 * must be there from the first call, without waiting for the end-of-turn save.
 */
final class CompactionInputProcessorTest extends KernelTestCase
{
    use UsesConnectors;

    public function testTheModelIsStoredBeforeTheFirstModelCall(): void
    {
        $store = self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
        $store->setup();
        $conversation = new MessageBag(Message::ofUser('Bonjour'));
        // What Agent::call does before the processors.
        $store->save($conversation);

        // An OpenRouter model pinned on a provider: its window is that provider's (MockOllama), not the default 16k.
        self::openRouter('qwen/qwen4-max', ['example-cloud']);
        self::getContainer()->get(CompactionInputProcessor::class)->processInput(new Input('qwen/qwen4-max', $conversation));

        $reloaded = $store->load($conversation->getId());
        self::assertSame('qwen/qwen4-max', $reloaded->getMetadata()->get(ConversationCompactor::MODEL_KEY));
        self::assertSame(131_072, self::getContainer()->get(ConversationCompactor::class)->status($reloaded)->window, 'The gauge read back from the store has the right window.');
    }
}
