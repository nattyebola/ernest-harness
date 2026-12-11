<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\ConversationRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class ChatRateLimitTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private string $local;
    private const int LIMIT = 10;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // One kernel for the whole test: the limiter state lives in an in-memory pool in the test environment.
        $this->client->disableReboot();
        $this->local = self::ollama();
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'a-strong-password');
        $users->save($user);

        return $user;
    }

    /**
     * A new conversation, from the home page: the "send" LiveAction of NewConversation.
     */
    private function create(string $text): TestLiveComponent
    {
        return $this->createLiveComponent('NewConversation', [], $this->client)
            ->submitForm(['message' => ['connector' => $this->local, 'text' => $text]], 'send');
    }

    /**
     * A message sent from the conversation page: the "send" LiveAction of ConversationView.
     */
    private function send(Conversation $conversation, string $text): TestLiveComponent
    {
        return $this->createLiveComponent('ConversationView', ['conversationId' => $conversation->getId()->toRfc4122()], $this->client)
            ->submitForm(['message' => ['text' => $text]], 'send');
    }

    /**
     * Turns queued by the last request (the in-memory transport is reset between requests).
     */
    private function turnCount(): int
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return \count(array_filter($transport->getSent(), static fn (\Symfony\Component\Messenger\Envelope $envelope): bool => $envelope->getMessage() instanceof AgentTurn));
    }

    public function testCreatingAndSendingShareOneBudgetPerAccount(): void
    {
        $this->client->loginUser($this->user('limit@example.test'));
        $this->create('first');
        self::assertSame(1, $this->turnCount());
        $conversation = self::getContainer()->get(ConversationRepository::class)->findAll()[0];
        for ($i = 2; $i <= self::LIMIT; ++$i) {
            $this->send($conversation, 'message '.$i);
            self::assertSame(1, $this->turnCount(), 'Message '.$i.' is within the budget.');
        }

        // One more, from the conversation: a warning in the re-rendered conversation, and no turn queued.
        $refused = $this->send($conversation, 'one too many');
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->turnCount());
        self::assertStringContainsString('Too many messages in a row', $refused->render()->crawler()->filter('.alert-warning')->text());

        // Creating a conversation draws on the same budget: the same warning, nothing created, the text kept.
        $refused = $this->create('new conversation')->render()->crawler();
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->turnCount());
        self::assertStringContainsString('Too many messages in a row', $refused->filter('.alert-warning')->text());
        self::assertSame('new conversation', $refused->filter('textarea[name="message[text]"]')->text());
        self::assertCount(1, self::getContainer()->get(ConversationRepository::class)->findAll());
    }

    public function testAnotherAccountHasItsOwnBudget(): void
    {
        $this->client->loginUser($this->user('first@example.test'));
        for ($i = 1; $i <= self::LIMIT; ++$i) {
            $this->create('question '.$i);
        }
        $this->create('one too many');
        self::assertSame(0, $this->turnCount());

        $this->client->loginUser($this->user('second@example.test'));
        $this->create('my first question');
        self::assertSame(1, $this->turnCount());
        self::assertCount(self::LIMIT + 1, self::getContainer()->get(ConversationRepository::class)->findAll());
    }
}
