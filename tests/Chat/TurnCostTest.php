<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\Guard\EmptyAnswer;
use App\Chat\TranscriptBuilder;
use App\Chat\TranscriptEntry;
use App\Chat\TurnRetry;
use App\Chat\Usage;
use App\Entity\Conversation;
use App\Entity\User;
use App\OpenRouter\OpenRouterResultConverter;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;
use Twig\Environment;

/**
 * The cost of each turn in the thread: the sum of its model calls (OpenRouter's usage.cost stored on each assistant
 * message), a "$" at the foot of the turn whose title gives it, with the real price (×1.296: 8 % fee on a 10 $ top-up, 20 % VAT).
 */
final class TurnCostTest extends KernelTestCase
{
    use UsesConnectors;

    public function testEachTurnShowsWhatItsModelCallsCost(): void
    {
        $conversation = $this->conversation();
        $call = new ToolCall('0', 'run_command', ['command' => 'ls']);
        $retry = new TurnRetry(EmptyAnswer::NAME)->message('Réponds.');
        $store = self::getContainer()->get(MessageStoreInterface::class);
        $store->save(MessageBag::forId(
            $conversation->getId(),
            Message::ofUser('Liste les fichiers'),
            $this->paid(Message::ofAssistant($call), 0.001),
            Message::ofToolCall($call, 'a.txt'),
            // The harness's retry stays in the turn it retries.
            $retry,
            $this->paid(Message::ofAssistant('Il y a a.txt.'), 0.002),
            Message::ofUser('Merci'),
            // No cost (a local model): nothing shown.
            Message::ofAssistant('De rien.'),
        ));

        $entries = self::getContainer()->get(TranscriptBuilder::class)->build($conversation);

        $costs = array_values(array_filter($entries, static fn (TranscriptEntry $entry): bool => TranscriptEntry::COST === $entry->kind));
        self::assertCount(1, $costs);
        $usage = $costs[0]->usage;
        self::assertInstanceOf(Usage::class, $usage);
        self::assertSame(2, $usage->calls);
        self::assertEqualsWithDelta(0.003, $usage->cost, 1e-12);
        self::assertEqualsWithDelta(0.003888, $usage->realCost, 1e-12);
        self::assertSame(TranscriptEntry::USER, $entries[array_search($costs[0], $entries, true) + 1]->kind, 'Shown at the end of its turn.');

        $html = new Crawler(self::getContainer()->get(Environment::class)->render('chat/_entry.html.twig', ['entry' => $costs[0]]));
        // ICU may put a (non-breaking) space after the dollar sign once fraction digits are set.
        self::assertMatchesRegularExpression('/^Tokens not reported\n\$\s?0\.0039$/u', (string) $html->filter('.chat-usage')->attr('data-bs-title'), 'The real price only.');
    }

    public function testATinyCostOrEnergyIsNotShownAsZero(): void
    {
        $html = new Crawler(self::getContainer()->get(Environment::class)->render('chat/_entry.html.twig', [
            'entry' => new TranscriptEntry(TranscriptEntry::COST, '', usage: new Usage(1, 10, 2, null, 0.00000104, 0.0000013)),
        ]));

        self::assertMatchesRegularExpression('/^Tokens: 12\n< 0\.01 min of oven on\n< \$\s?0\.0001$/u', (string) $html->filter('.chat-usage')->attr('data-bs-title'));
    }

    public function testATurnWithoutCostHasNoDollarSign(): void
    {
        $html = new Crawler(self::getContainer()->get(Environment::class)->render('chat/_entry.html.twig', [
            'entry' => new TranscriptEntry(TranscriptEntry::COST, '', usage: new Usage(1, 1300, 20, null, null, null)),
        ]));

        self::assertCount(0, $html->filter('.chat-usage, .chat-turn-usage'), 'A local model: tokens but no cost, no "$".');
    }

    private function paid(AssistantMessage $message, float $cost): AssistantMessage
    {
        $message->getMetadata()->add(OpenRouterResultConverter::METADATA, ['cost' => $cost, 'provider' => 'Alibaba', 'generation' => null]);

        return $message;
    }

    private function conversation(): Conversation
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $owner = new User();
        $owner->setEmail('marie@example.com');
        self::getContainer()->get(UserManager::class)->changePassword($owner, 'un-mot-de-passe-solide');
        $entityManager->persist($owner);
        $conversation = new Conversation(Uuid::v7(), $owner, 'Fichiers', self::openRouter());
        $entityManager->persist($conversation);
        $entityManager->flush();

        return $conversation;
    }
}
