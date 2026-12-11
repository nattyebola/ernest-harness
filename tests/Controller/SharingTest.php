<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\ModelCall;
use App\Entity\SharingSetting;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\SharingSettingRepository;
use App\Repository\UserRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Sharing paid models, from the browser: the share in the composer's "Context", a message refused when the share is used, the admin page
 * "Sharing" and the shares of an account.
 */
final class SharingTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private string $local;
    private string $paid;
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->persist(new SharingSetting(10000, 5000, 10.0, new \DateTimeImmutable(), 'admin@example.test'));
        $this->entityManager->flush();
        $this->local = self::ollama();
        $this->paid = self::openRouter();
    }

    public function testTheConversationPageShowsTheAccountsShare(): void
    {
        $lea = $this->user('lea@example.test');
        $this->user('tom@example.test');
        $this->spent($lea, 1234);
        $conversation = $this->conversationOf($lea);
        $this->client->loginUser($lea);

        $crawler = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());

        self::assertResponseIsSuccessful();
        // In the composer's "Context"; the shared envelope's figures stay in the admin.
        $gauge = $crawler->filter('#context-status #context-panel');
        self::assertStringContainsString('Your share this month (tokens)', $gauge->text());
        self::assertStringContainsString('1,234 / 5,000', $gauge->text());
        self::assertSame('1,234 of 5,000 tokens (25%)', $gauge->filter('[role="progressbar"][aria-labelledby="context-share-label"]')->attr('aria-valuetext'), 'The bar says its tokens.');
        self::assertStringNotContainsString('All accounts:', $gauge->text());
        // 0.001 $ list price for 1,234 tokens, real price: the share's dollar equivalent and what is left to share.
        $perToken = 0.001 * 1.296 / 1234;
        // And in minutes of oven on (0.3 Wh per 1,000 tokens, 1,200 W): 0.02 of 0.08 min.
        self::assertStringContainsString('≈ $0.0013 of $'.round(5000 * $perToken, 4).' · 0.02 of 0.08 min of oven', $gauge->text());
        self::assertStringNotContainsString('Left to share', $gauge->text());
    }

    public function testAMessageIsRefusedOnceTheShareIsUsedButALocalModelMayStillBeUsed(): void
    {
        $lea = $this->user('lea@example.test');
        $this->spent($lea, 10000);
        $this->client->loginUser($lea);

        $refused = $this->createLiveComponent('NewConversation', [], $this->client)
            ->submitForm(['message' => ['connector' => $this->paid, 'text' => 'Bonjour']], 'send')
            ->render()->crawler();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Your share of this month', $refused->filter('.alert-warning')->text());
        self::assertSame('Bonjour', $refused->filter('textarea[name="message[text]"]')->text(), 'The text stays in the form.');
        self::assertSame(0, $this->turnCount());

        $this->createLiveComponent('NewConversation', [], $this->client)
            ->submitForm(['message' => ['connector' => $this->local, 'text' => 'Bonjour']], 'send');
        self::assertSame(1, $this->turnCount(), 'Local models are free: not limited.');
    }

    public function testFromAConversationTheMessageIsRefusedToo(): void
    {
        $lea = $this->user('lea@example.test');
        $this->spent($lea, 10000);
        $conversation = $this->conversationOf($lea);
        $this->client->loginUser($lea);

        $refused = $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['message' => ['text' => 'Encore']], 'send')
            ->render()->crawler();

        self::assertStringContainsString('Your share of this month', $refused->filter('.alert-warning')->text());
        self::assertSame(0, $this->turnCount());
    }

    public function testTheSharingPageIsForAdminsOnly(): void
    {
        $this->client->loginUser($this->user('lea@example.test'));
        $this->client->request('GET', '/admin/quotas');

        self::assertResponseStatusCodeSame(403);
    }

    public function testAnAdminSeesEachAccountsShareAndChangesTheLimits(): void
    {
        $admin = $this->user('admin@example.test', admin: true);
        $tom = $this->user('tom@example.test');
        $tom->setTokenShares(4);
        $this->entityManager->flush();
        $this->spent($tom, 2000);
        $this->user('local@example.test', paid: false);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/quotas');

        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn ($row): array => $row->filter('td')->each(static fn ($cell): string => trim($cell->text())));
        // Shares in tokens, then their dollar equivalent at the recent average (0.001 $ for 2,000 tokens, real price).
        self::assertSame(['admin@example.test', '1', '2,000≈ $0.0013', '0 (0%)'], \array_slice($rows[0], 0, 4));
        self::assertSame(['tom@example.test', '4', '8,000≈ $0.0052', '2,000 (25%)'], \array_slice($rows[1], 0, 4));
        self::assertCount(2, $rows, 'An account without a paid model takes no part.');
        self::assertSelectorTextContains('main', 'Left to share: 8,000 tokens');
        self::assertSelectorTextContains('main', 'real average of the last 30 days');

        $this->createLiveComponent('SharingForm', [], $this->client)
            ->submitForm(['sharing' => ['monthlyTokens' => 20000, 'turnTokens' => 3000, 'monthlyDollars' => '5.50']], 'save');

        self::assertResponseRedirects('/admin/quotas');
        $this->entityManager->clear();
        $setting = self::getContainer()->get(SharingSettingRepository::class)->current();
        self::assertNotNull($setting);
        self::assertSame([20000, 3000, 5.5, 'admin@example.test'], [$setting->getMonthlyTokens(), $setting->getTurnTokens(), $setting->getMonthlyDollars(), $setting->getUpdatedBy()]);
    }

    public function testTheAccountFormSetsTheShares(): void
    {
        $admin = $this->user('admin@example.test', admin: true);
        $tom = $this->user('tom@example.test');
        $this->client->loginUser($admin);

        $this->createLiveComponent('UserForm', ['initialFormData' => $tom], $this->client)
            ->submitForm(['user_admin' => ['tokenShares' => 3]], 'save');

        self::assertResponseRedirects('/admin/users');
        $this->entityManager->clear();
        self::assertSame(3, self::getContainer()->get(UserRepository::class)->findOneByEmail('tom@example.test')?->getTokenShares());
    }

    private function user(string $email, bool $admin = false, bool $paid = true): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $user->setAdmin($admin);
        $user->setModelAccess([$this->paid => $paid]);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'a-strong-password');
        $users->save($user);

        return $user;
    }

    private function conversationOf(User $owner): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, 'Bonjour', $this->paid);
        $this->entityManager->persist($conversation);
        $this->entityManager->flush();

        return $conversation;
    }

    private function spent(User $user, int $tokens): void
    {
        $this->entityManager->persist(new ModelCall(new \DateTimeImmutable(), 'qwen/qwen4-max', 0.001, $user->getId(), promptTokens: $tokens, completionTokens: 0, turnId: '0193d1a0-0000-7000-8000-0000000000e1'));
        $this->entityManager->flush();
    }

    /**
     * Turns queued by the last request (the in-memory transport is reset between requests).
     */
    private function turnCount(): int
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return \count(array_filter($transport->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AgentTurn));
    }
}
