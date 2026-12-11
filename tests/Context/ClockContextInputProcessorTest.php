<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\ClockContextInputProcessor;
use App\Context\ConversationPreferences;
use App\Context\MessageText;
use App\Tests\TestTranslator;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Clock\MockClock;

final class ClockContextInputProcessorTest extends TestCase
{
    public function testOnlyLastUserMessageOfTheSentCopyGetsTheDate(): void
    {
        $conversation = new MessageBag(
            Message::forSystem('Tu es un assistant.'),
            Message::ofUser('Bonjour'),
            Message::ofAssistant('Salut !'),
            Message::ofUser('Quelle heure est-il ?'),
        );
        $input = new Input('qwen3:14b', $conversation);

        new ClockContextInputProcessor(new MockClock('2026-11-25 10:42:00', 'UTC'), TestTranslator::create('fr'), 'Europe/Paris')->processInput($input);

        $sent = $input->getMessageBag()->getMessages();
        self::assertSame("Quelle heure est-il ? \n\n[Contexte : nous sommes le mercredi 25 novembre 2026, 11:42, fuseau Europe/Paris]", MessageText::of($sent[3]));
        // The system prompt and the previous turns do not change: the provider's prefix cache stays valid.
        self::assertSame('Bonjour', MessageText::of($sent[1]));
        self::assertSame('Tu es un assistant.', (string) $conversation->getSystemMessage()?->getContent());
        // The original conversation object (the stored one) is not modified.
        self::assertSame('Quelle heure est-il ?', MessageText::of($conversation->getMessages()[3]));
    }

    public function testUsesTheLanguageAndTimezoneOfTheConversation(): void
    {
        // Preferences carried by the conversation: they take precedence over the default time zone.
        $conversation = ConversationPreferences::apply(new MessageBag(Message::ofUser('What time is it?')), 'en', 'America/Toronto');
        $input = new Input('qwen3:14b', $conversation);

        new ClockContextInputProcessor(new MockClock('2026-11-25 10:42:00', 'UTC'), TestTranslator::create('en'), 'Europe/Paris')->processInput($input);

        self::assertSame("What time is it? \n\n[Context: it is Wednesday 25 November 2026, 05:42, time zone America/Toronto]", MessageText::of($input->getMessageBag()->getMessages()[0]));
    }
}
