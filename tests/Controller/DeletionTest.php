<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Conversation;
use App\Entity\User;
use App\Repository\TurnRepository;
use App\Repository\UserRepository;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use App\Workspace\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * Deletions from the browser: a conversation (owner or admin), an account (admin, cascading),
 * with their files in the workspace.
 */
final class DeletionTest extends WebTestCase
{
    use UsesConnectors;

    private const string TURN = '0193d1a0-0000-7000-8000-000000000001';

    private KernelBrowser $client;

    /** @var array<string, string> working directory of each created conversation, by id */
    private array $workDirectories = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function turns(): TurnRepository
    {
        return self::getContainer()->get(TurnRepository::class);
    }

    private function workspace(): Workspace
    {
        return self::getContainer()->get(Workspace::class);
    }

    private function store(): MessageStoreInterface
    {
        return self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
    }

    private function user(string $email, bool $admin = false): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setAdmin($admin);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-mot-de-passe-solide');
        $users->save($user);

        return $user;
    }

    /**
     * A conversation with its history in the MessageStore, as after a real turn,
     * a draft in its working directory and a file to keep in the owner's folder.
     */
    private function conversationOf(User $owner, string $title = 'Question'): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, $title, self::ollama());
        $this->entityManager()->persist($conversation);
        $this->entityManager()->flush();
        $this->store()->save(MessageBag::forId($conversation->getId(), Message::ofUser($title), Message::ofAssistant('Réponse')));
        $workDirectory = $this->workspace()->conversationDirectoryOf($owner, $conversation->getId());
        new Filesystem()->dumpFile($workDirectory.'/brouillon.sh', 'echo test');
        new Filesystem()->dumpFile($this->workspace()->directoryOf($owner).'/rapport.md', 'à garder');
        $this->workDirectories[$conversation->getId()->toRfc4122()] = $workDirectory;

        return $conversation;
    }

    private function assertDeleted(Conversation $conversation): void
    {
        $id = $conversation->getId();
        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(Conversation::class, $id), 'Record deleted.');
        self::assertCount(0, $this->store()->load($id), 'History deleted (no orphan in ai_conversations).');
        self::assertDirectoryDoesNotExist($this->workDirectories[$id->toRfc4122()], 'Working directory deleted.');
    }

    private function assertKept(Conversation $conversation): void
    {
        $id = $conversation->getId();
        $this->entityManager()->clear();
        self::assertNotNull($this->entityManager()->find(Conversation::class, $id));
        self::assertCount(2, $this->store()->load($id));
        self::assertFileExists($this->workDirectories[$id->toRfc4122()].'/brouillon.sh');
    }

    public function testOwnerDeletesAConversationAndItsHistory(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->client->loginUser($marie);
        MockOllama::reset();
        $filesWhenStopped = null;
        MockOllama::$onRequest = function (string $method, string $url) use ($conversation, &$filesWhenStopped): void {
            if (str_ends_with($url, '/session/stop')) {
                $filesWhenStopped = is_dir($this->workDirectories[$conversation->getId()->toRfc4122()]);
            }
        };

        $crawler = $this->client->request('GET', '/');
        $this->client->submit($crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"]')->form());

        self::assertResponseRedirects('/');
        $this->assertDeleted($conversation);
        $stops = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/session/stop')));
        self::assertCount(1, $stops, 'Its shell in the sandbox is stopped now, not after 10 minutes idle.');
        self::assertSame(['conversation' => $conversation->getId()->toRfc4122()], json_decode($stops[0]['body'], true));
        self::assertTrue($filesWhenStopped, 'Stopped before its files go: a background job would write new ones meanwhile.');
        self::assertFileExists($this->workspace()->directoryOf($marie).'/rapport.md', 'The user\'s files remain.');
    }

    public function testSomeoneElseCannotDeleteIt(): void
    {
        $conversation = $this->conversationOf($this->user('marie@example.com'));
        $this->client->loginUser($this->user('paul@example.com'));

        // Access control comes before the CSRF token: even without a valid token, it is a 403.
        $this->client->request('POST', '/conversations/'.$conversation->getId().'/delete', ['_token' => 'quelconque']);

        self::assertResponseStatusCodeSame(403);
        $this->assertKept($conversation);
    }

    public function testAdminSeesTitlesOnlyAndCanDeleteAConversationOfSomeoneElse(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie, 'Projet secret');
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $this->client->request('GET', '/conversations/'.$conversation->getId());
        self::assertResponseStatusCodeSame(403, 'An admin does not read other people\'s conversations.');

        $crawler = $this->client->request('GET', '/admin/users/'.$marie->getId().'/conversations');
        self::assertSelectorTextContains('table', 'Projet secret');
        // A table with its headers, each row's delete button described by its conversation.
        self::assertSame(['Title', 'Model', 'Last activity', 'Actions'], $crawler->filter('thead th[scope="col"]')->each(static fn ($th): string => $th->text()));
        $row = $crawler->filter('tbody th[scope="row"]');
        self::assertSame('Projet secret', $row->text());
        self::assertSame($row->attr('id'), $crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"] button')->attr('aria-describedby'));
        $this->client->submit($crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"]')->form());

        self::assertResponseRedirects('/admin/users/'.$marie->getId().'/conversations');
        $this->assertDeleted($conversation);
    }

    public function testDeletionIsRefusedWhileATurnIsRunning(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->client->loginUser($marie);
        $crawler = $this->client->request('GET', '/');

        $this->turns()->add($conversation, self::TURN, 'Encore ?');
        self::assertTrue($this->turns()->claim(self::TURN));
        $this->client->submit($crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"]')->form());

        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-warning', 'still being written');
        $this->assertKept($conversation);
    }

    /**
     * Not taken by a worker yet: it goes with its conversation, and the worker that picks its message up skips it.
     */
    public function testAQueuedTurnGoesWithItsConversation(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->client->loginUser($marie);
        $crawler = $this->client->request('GET', '/');

        $this->turns()->add($conversation, self::TURN, 'Encore ?');
        $this->client->submit($crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"]')->form());

        $this->assertDeleted($conversation);
        self::assertFalse($this->turns()->claim(self::TURN));
    }

    /**
     * Its worker died two minutes ago: nothing will ever end this turn but the reaper, the deletion does not wait.
     */
    public function testATurnWhoseWorkerDiedDoesNotHoldTheDeletionUp(): void
    {
        $marie = $this->user('marie@example.com');
        $conversation = $this->conversationOf($marie);
        $this->client->loginUser($marie);
        $crawler = $this->client->request('GET', '/');

        $this->turns()->add($conversation, self::TURN, 'Encore ?');
        self::assertTrue($this->turns()->claim(self::TURN));
        $this->entityManager()->getConnection()->executeStatement("UPDATE turn SET heartbeat_at = NOW() - INTERVAL '2 minutes'");
        $this->client->submit($crawler->filter('form[action="/conversations/'.$conversation->getId().'/delete"]')->form());

        $this->assertDeleted($conversation);
    }

    public function testAdminDeletesAnAccountWithEverythingItOwns(): void
    {
        $paul = $this->user('paul@example.com');
        $first = $this->conversationOf($paul, 'Une');
        $second = $this->conversationOf($paul, 'Deux');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $folder = $this->workspace()->directoryOf($paul);

        $crawler = $this->client->request('GET', '/admin/users');
        $this->client->submit($crawler->filter('form[action="/admin/users/'.$paul->getId().'/delete"]')->form());

        self::assertResponseRedirects('/admin/users');
        $this->assertDeleted($first);
        $this->assertDeleted($second);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('paul@example.com'));
        self::assertDirectoryDoesNotExist($folder, 'The account\'s folder goes with it.');
    }

    public function testAdminCannotDeleteHimself(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $this->user('autre-admin@example.com', admin: true);
        $this->client->loginUser($admin);

        $crawler = $this->client->request('GET', '/admin/users');
        $button = $crawler->filter('form[action="/admin/users/'.$admin->getId().'/delete"] button');
        self::assertNotNull($button->attr('disabled'), 'Button disabled on one\'s own row.');

        // And refused server-side if the request is forced.
        $token = $crawler->filter('form[action="/admin/users/'.$admin->getId().'/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/users/'.$admin->getId().'/delete', ['_token' => $token]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'cannot delete your own account');
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('admin@example.com'));
    }

    public function testAccountDeletionIsAllOrNothingWhenATurnIsRunning(): void
    {
        $paul = $this->user('paul@example.com');
        $idle = $this->conversationOf($paul, 'Au repos');
        $busy = $this->conversationOf($paul, 'En cours');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/users');

        $this->turns()->add($busy, self::TURN, 'Encore ?');
        self::assertTrue($this->turns()->claim(self::TURN));
        $this->client->submit($crawler->filter('form[action="/admin/users/'.$paul->getId().'/delete"]')->form());

        $this->assertKept($idle);
        $this->assertKept($busy);
        self::assertNotNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('paul@example.com'));
    }
}
