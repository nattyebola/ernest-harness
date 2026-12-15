<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Chat\TurnStatus;
use App\Entity\Conversation;
use App\Entity\User;
use App\Message\AgentTurn;
use App\Repository\ConversationRepository;
use App\Repository\TurnRepository;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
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

    private function endTurn(Conversation $conversation): void
    {
        $turns = self::getContainer()->get(TurnRepository::class);
        self::assertTrue($turns->finish($turns->active($conversation->getId())?->getId() ?? '', TurnStatus::Finished, from: TurnStatus::active()));
    }

    /**
     * Refused while a turn runs, a message uses nothing of the budget.
     */
    public function testAMessageRefusedByARunningTurnCostsNothing(): void
    {
        $this->client->loginUser($this->user('busy@example.test'));
        $this->create('first');
        $conversation = self::getContainer()->get(ConversationRepository::class)->findAll()[0];
        for ($i = 0; $i < self::LIMIT; ++$i) {
            $refused = $this->send($conversation, 'too early');
        }
        self::assertStringContainsString('has not finished answering', $refused->render()->crawler()->filter('.alert-warning')->text());
        self::assertQueuedMessageCount(1, 'async', AgentTurn::class);

        $this->endTurn($conversation);
        $this->send($conversation, 'now');
        self::assertQueuedMessageCount(2, 'async', AgentTurn::class);
    }

    public function testCreatingAndSendingShareOneBudgetPerAccount(): void
    {
        $this->client->loginUser($this->user('limit@example.test'));
        $this->create('first');
        self::assertQueuedMessageCount(1, 'async', AgentTurn::class);
        $conversation = self::getContainer()->get(ConversationRepository::class)->findAll()[0];
        for ($i = 2; $i <= self::LIMIT; ++$i) {
            $this->endTurn($conversation);
            $this->send($conversation, 'message '.$i);
            self::assertQueuedMessageCount($i, 'async', AgentTurn::class, 'Message '.$i.' is within the budget.');
        }

        $this->endTurn($conversation);

        // One more, from the conversation: a warning in the re-rendered conversation, and no turn queued.
        $refused = $this->send($conversation, 'one too many');
        self::assertResponseIsSuccessful();
        self::assertQueuedMessageCount(self::LIMIT, 'async', AgentTurn::class);
        self::assertStringContainsString('Too many messages in a row', $refused->render()->crawler()->filter('.alert-warning')->text());

        // Creating a conversation draws on the same budget: the same warning, nothing created, the text kept.
        $refused = $this->create('new conversation')->render()->crawler();
        self::assertResponseIsSuccessful();
        self::assertQueuedMessageCount(self::LIMIT, 'async', AgentTurn::class);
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
        self::assertQueuedMessageCount(self::LIMIT, 'async', AgentTurn::class);

        $this->client->loginUser($this->user('second@example.test'));
        $this->create('my first question');
        self::assertQueuedMessageCount(self::LIMIT + 1, 'async', AgentTurn::class);
        self::assertCount(self::LIMIT + 1, self::getContainer()->get(ConversationRepository::class)->findAll());
    }
}
