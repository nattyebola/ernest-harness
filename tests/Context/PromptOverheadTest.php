<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\ConversationCompactor;
use App\Context\ConversationPreferences;
use App\Context\PromptOverhead;
use App\Context\TokenEstimator;
use App\SystemPrompt\SystemPrompts;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The context gauge and the compaction threshold count what every call sends besides the history.
 */
final class PromptOverheadTest extends KernelTestCase
{
    public function testTheOverheadHoldsTheSystemPromptTheToolsAndTheInjectedContextInTheConversationsLanguage(): void
    {
        $container = self::getContainer();
        $overhead = $container->get(PromptOverhead::class)->of($this->conversation('en'), null);

        $prompts = $container->get(SystemPrompts::class);
        $translator = $container->get(TranslatorInterface::class);
        self::assertStringContainsString($prompts->effective(null, 'en'), $overhead);
        self::assertStringNotContainsString($prompts->default('fr'), $overhead, 'The conversation speaks English.');
        self::assertStringContainsString('"name":"run_command"', $overhead);
        self::assertStringContainsString($translator->trans('context.terminal', [], 'prompts', 'en'), $overhead);
        self::assertStringContainsString('Europe/Paris', $overhead, 'The clock line, in the conversation\'s timezone.');
    }

    public function testTheCompactorCountsTheOverheadOnTopOfTheHistory(): void
    {
        $container = self::getContainer();
        $conversation = $this->conversation('fr');

        $status = $container->get(ConversationCompactor::class)->status($conversation);

        $overhead = $container->get(PromptOverhead::class)->of($conversation, null);
        $estimator = new TokenEstimator();
        self::assertSame($estimator->estimate($conversation->getMessages(), $overhead), $status->estimatedTokens);
        // The system prompt alone weighs far more than the question: what a gauge counting the messages only would leave out.
        self::assertGreaterThan(10 * $estimator->estimate($conversation->getMessages()), $status->estimatedTokens);
    }

    private function conversation(string $locale): MessageBag
    {
        return ConversationPreferences::apply(new MessageBag(Message::ofUser('Bonjour ?')), $locale, 'Europe/Paris');
    }
}
