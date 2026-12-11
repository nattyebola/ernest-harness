<?php

declare(strict_types=1);

namespace App\Tests\Sharing;

use App\Chat\CurrentConversation;
use App\Chat\TurnFailure;
use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\SharingSetting;
use App\Entity\User;
use App\Sharing\AccountShare;
use App\Sharing\LimitReached;
use App\Sharing\Sharing;
use App\Sharing\TokenPrice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * The sharing limits, checked by SharingGuard right before each call to the real OpenRouter platform: a refused
 * call never reaches OpenRouter.
 */
final class SharingGuardTest extends KernelTestCase
{
    use UsesConnectors;

    private const int ENVELOPE = 9000;
    private const int TURN = 5000;

    private EntityManagerInterface $entityManager;
    /** The paid model the accounts share: qwen/qwen4-max on OpenRouter. */
    private string $connector;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->persist(new SharingSetting(self::ENVELOPE, self::TURN, 10.0, new \DateTimeImmutable(), 'admin@example.test'));
        $this->entityManager->flush();
        MockOllama::reset();
        $this->connector = self::openRouter();
    }

    protected function tearDown(): void
    {
        self::getContainer()->get(CurrentConversation::class)->reset();
        parent::tearDown();
    }

    public function testTheEnvelopeIsSplitByShareBetweenTheAccountsAllowedAPaidModel(): void
    {
        $this->account('lea@example.test', shares: 1);
        $this->account('tom@example.test', shares: 2);
        $local = $this->account('local@example.test', paid: false);

        $accounts = self::getContainer()->get(Sharing::class)->accounts();

        self::assertSame(
            ['lea@example.test' => 3000, 'tom@example.test' => 6000],
            array_column(array_map(static fn (AccountShare $account): array => [$account->user->getEmail(), $account->share], $accounts), 1, 0),
        );
        self::assertNull(self::getContainer()->get(Sharing::class)->statusOf($local), 'Local models only: no share, no gauge.');
    }

    public function testACallWithinTheShareGoesThroughAndIsCounted(): void
    {
        $conversation = $this->conversationOf($this->account('lea@example.test'));
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Bonjour', 0.0004, prompt: 1200, completion: 30)];

        self::assertSame('Bonjour', $this->call()->asText());

        $status = self::getContainer()->get(Sharing::class)->statusOf($conversation->getOwner());
        self::assertNotNull($status);
        self::assertSame([1230, self::ENVELOPE, 1230], [$status->used, $status->share, $status->totalUsed]);
    }

    public function testOnceTheShareIsUsedTheNextCallIsRefusedBeforeReachingOpenRouter(): void
    {
        $lea = $this->account('lea@example.test');
        $this->account('tom@example.test');
        $this->conversationOf($lea);
        $this->spent($lea, 4500, '0193d1a0-0000-7000-8000-0000000000e1');
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Jamais envoyé', 0.0004)];

        $this->assertRefused(TurnFailure::SHARE_SPENT);
    }

    public function testLastMonthsTokensDoNotCount(): void
    {
        $lea = $this->account('lea@example.test');
        $this->conversationOf($lea);
        $sharing = self::getContainer()->get(Sharing::class);
        $this->spent($lea, self::ENVELOPE, '0193d1a0-0000-7000-8000-0000000000e2', $sharing->monthStart()->modify('-1 second'));
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Bonjour', 0.0004)];

        self::assertSame('Bonjour', $this->call()->asText());
    }

    public function testATurnThatReachedItsBudgetStopsWhileTheNextTurnMayGo(): void
    {
        $lea = $this->account('lea@example.test');
        $conversation = $this->conversationOf($lea, '0193d1a0-0000-7000-8000-0000000000e3');
        $this->spent($lea, self::TURN, '0193d1a0-0000-7000-8000-0000000000e3');
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Bonjour', 0.0004)];

        $this->assertRefused(TurnFailure::TURN_BUDGET);

        self::getContainer()->get(CurrentConversation::class)->set($conversation, '0193d1a0-0000-7000-8000-0000000000e4');
        self::assertSame('Bonjour', $this->call()->asText());
    }

    public function testTheSafetyNetInDollarsStopsEveryPaidCallConsoleIncluded(): void
    {
        // 8 $ list price = 10.37 $ real (fee and VAT): over the 10 $ net.
        $this->entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 8.0));
        $this->entityManager->flush();
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Jamais envoyé', 0.0004)];

        $this->assertRefused(TurnFailure::HARNESS_BUDGET);
    }

    public function testLocalModelsAreNeverLimited(): void
    {
        $lea = $this->account('lea@example.test');
        $this->spent($lea, self::ENVELOPE, '0193d1a0-0000-7000-8000-0000000000e1');
        $sharing = self::getContainer()->get(Sharing::class);

        self::assertNull($sharing->refusal($lea, self::ollama()));
        self::assertSame(TurnFailure::SHARE_SPENT, $sharing->refusal($lea, $this->connector));
    }

    public function testTokensAreWorthTheRecentAverageRealPrice(): void
    {
        // 0.01 $ list price for 10,000 tokens: 1.296 $ real per million (fee and VAT).
        $this->entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.01, promptTokens: 9000, completionTokens: 1000));
        $this->entityManager->flush();

        $price = self::getContainer()->get(Sharing::class)->tokenPrice();

        self::assertNotNull($price);
        self::assertSame(TokenPrice::AVERAGE, $price->source);
        self::assertEqualsWithDelta(1.296, $price->perMillion(), 1e-9);
    }

    public function testWithoutRecentCallsTokensAreWorthTheFirstOpenRouterConnectorsInputPrice(): void
    {
        // No call in 30 days: qwen/qwen4-max's input price (1.425 $ per million), real price.
        $this->entityManager->persist(new ModelCall(new \DateTimeImmutable('-31 days'), 'qwen/qwen4-max', 0.5, promptTokens: 1000, completionTokens: 0));
        $this->entityManager->flush();

        $price = self::getContainer()->get(Sharing::class)->tokenPrice();

        self::assertNotNull($price);
        self::assertSame(TokenPrice::MODEL, $price->source);
        self::assertEqualsWithDelta(1.425 * 1.296, $price->perMillion(), 1e-9);
    }

    private function assertRefused(string $kind): void
    {
        try {
            $this->call();
            self::fail('The call should have been refused.');
        } catch (LimitReached $limit) {
            self::assertSame($kind, $limit->kind);
        }
        self::assertSame([], array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')), 'Nothing was sent to OpenRouter.');
    }

    private function call(): DeferredResult
    {
        return self::getContainer()->get('ai.platform.openrouter')->invoke('qwen/qwen4-max', new MessageBag(Message::ofUser('Salut')));
    }

    private function account(string $email, int $shares = 1, bool $paid = true): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setTokenShares($shares);
        $user->setModelAccess([$this->connector => $paid]);
        self::getContainer()->get(UserManager::class)->changePassword($user, 'un-mot-de-passe-solide');
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }

    /**
     * A worker turn of this account is running (what AgentTurnHandler sets).
     */
    private function conversationOf(User $owner, string $turnId = '0193d1a0-0000-7000-8000-000000000001'): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $this->connector);
        $this->entityManager->persist($conversation);
        $this->entityManager->flush();
        self::getContainer()->get(CurrentConversation::class)->set($conversation, $turnId);

        return $conversation;
    }

    private function spent(User $user, int $tokens, string $turnId, ?\DateTimeImmutable $at = null): void
    {
        $this->entityManager->persist(new ModelCall($at ?? new \DateTimeImmutable(), 'qwen/qwen4-max', 0.001, $user->getId(), promptTokens: $tokens - 100, completionTokens: 100, turnId: $turnId));
        $this->entityManager->flush();
    }
}
