<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Message\AgentTurn;
use App\Message\BankImagesRequested;
use App\Messenger\FailedMessages;
use App\User\UserManager;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;

/**
 * Admin section "Failures": the messages of the "failed" transport, read and
 * deleted from the administration, never their content.
 */
final class FailureAdminTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testOnlyAnAdministratorSeesTheFailures(): void
    {
        $this->client->request('GET', '/admin/failures');
        self::assertResponseRedirects('/login');

        $this->client->loginUser($this->user('marie@example.com'));
        $this->client->request('GET', '/admin/failures');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/failures/delete', ['_token' => 'quelconque']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testNoFailureNoBadge(): void
    {
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $crawler = $this->client->request('GET', '/admin/failures');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Failed messages');
        self::assertSelectorTextContains('.sections-content', 'No failed message.');
        self::assertSame('Failures', trim($crawler->filter('#admin-nav a[href="/admin/failures"]')->text()));
        self::assertSelectorNotExists('#admin-nav .badge');
        self::assertSelectorNotExists('form[action="/admin/failures/delete"]');
    }

    public function testAFailedTurnShowsItsErrorButNeverItsQuestion(): void
    {
        $this->failWith(new AgentTurn('conversation-id', 'turn-id', 'Ma question très personnelle'), new \RuntimeException('The turn failed', 0, new \LogicException('Provider answered 500')), 'async');
        $this->failWith(new BankImagesRequested('conversation-id', 'fr', ['Tour Eiffel']), new \RuntimeException('Wikimedia unreachable'), 'background');
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        // Every admin page carries the badge, named for assistive technologies.
        $crawler = $this->client->request('GET', '/admin/users');
        $badge = $crawler->filter('#admin-nav a[href="/admin/failures"] .badge.text-bg-danger');
        self::assertSame('2', $badge->filter('[aria-hidden="true"]')->text());
        self::assertSame('2 failed messages', $badge->filter('.visually-hidden')->text());

        $crawler = $this->client->request('GET', '/admin/failures');
        self::assertResponseIsSuccessful();
        $items = $crawler->filter('ol.admin-failures > li.list-group-item');
        self::assertCount(2, $items);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Ma question très personnelle', $content, 'A turn\'s question stays its account\'s.');
        self::assertStringNotContainsString('Tour Eiffel', $content, 'No message content at all.');

        $turn = $items->reduce(static fn ($item): bool => str_contains($item->filter('h2')->text(), 'AgentTurn'));
        self::assertCount(1, $turn);
        self::assertStringContainsString('async', $turn->text());
        self::assertStringContainsString('RuntimeException', $turn->text());
        self::assertStringContainsString('The turn failed', $turn->text());
        // Where it was thrown, relative to the project, and what it wrapped, folded.
        self::assertStringContainsString('tests/Controller/FailureAdminTest.php:', $turn->filter('details dd code')->first()->text());
        self::assertStringContainsString('Location and 1 cause', $turn->filter('details summary')->text());
        self::assertStringContainsString('Provider answered 500', $turn->filter('details')->text());
        // Its "Delete" says which message it deletes.
        self::assertSame($turn->filter('h2')->attr('id'), $turn->filter('form button')->attr('aria-describedby'));
    }

    public function testDeleteOneThenAll(): void
    {
        foreach (range(1, 3) as $i) {
            $this->failWith(new AgentTurn('conversation-id', 'turn-'.$i, 'question'), new \RuntimeException('Failure '.$i), 'async');
        }
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $failures = self::getContainer()->get(FailedMessages::class);

        $crawler = $this->client->request('GET', '/admin/failures');
        $this->client->submit($crawler->filter('ol.admin-failures form')->first()->form());
        self::assertResponseRedirects('/admin/failures');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Failed message deleted.');
        self::assertSame(2, $failures->count());
        self::assertCount(2, $crawler->filter('ol.admin-failures > li'));

        // A message already gone (another tab, the console): no error, the list says the rest.
        $this->client->request('POST', '/admin/failures/999999/delete', ['_token' => $crawler->filter('ol.admin-failures form input[name="_token"]')->attr('value')]);
        self::assertResponseRedirects('/admin/failures');
        self::assertSame(2, $failures->count());

        $crawler = $this->client->request('GET', '/admin/failures');
        $deleteAll = $crawler->filter('form[action="/admin/failures/delete"]');
        self::assertSame('Delete the 2 failed messages? They will not be retried.', $deleteAll->attr('data-turbo-confirm'));
        $this->client->submit($deleteAll->form());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Failed messages deleted.');
        self::assertSame(0, $failures->count());
        self::assertSelectorNotExists('#admin-nav .badge');
    }

    /**
     * A message whose class is gone (no backward compatibility during development): listed as unreadable, deletable.
     */
    public function testAnUnreadableMessageCanStillBeDeleted(): void
    {
        $now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
        self::getContainer()->get(Connection::class)->insert('messenger_messages', [
            'body' => addslashes(serialize(new Envelope(new \stdClass()))),
            'headers' => '[]',
            'queue_name' => 'failed',
            'created_at' => $now,
            'available_at' => $now,
        ]);
        // A class of the same length put in its place after serialization: unserialize() cannot find it.
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE messenger_messages SET body = replace(body, 'stdClass', 'App\\Gone') WHERE queue_name = 'failed'");
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $crawler = $this->client->request('GET', '/admin/failures');
        $item = $crawler->filter('ol.admin-failures > li');
        self::assertCount(1, $item);
        self::assertSame('Unreadable message', $item->filter('h2')->text());
        self::assertStringContainsString('unknown date', $item->text());

        $this->client->submit($item->filter('form')->form());
        self::assertSame(0, self::getContainer()->get(FailedMessages::class)->count());
    }

    public function testAForgedTokenDeletesNothing(): void
    {
        $this->failWith(new AgentTurn('conversation-id', 'turn-id', 'question'), new \RuntimeException('Failure'), 'async');
        $this->client->loginUser($this->user('admin@example.com', admin: true));

        $this->client->request('POST', '/admin/failures/delete', ['_token' => 'quelconque']);

        // #[IsCsrfTokenValid] throws InvalidCsrfTokenException, an authentication exception: Symfony's firewall sends
        // it to the login page, before the controller.
        self::assertResponseRedirects('/login');
        self::assertSame(1, self::getContainer()->get(FailedMessages::class)->count());
    }

    /**
     * What Messenger's SendFailedMessageToFailureTransportListener sends: the message and its failure's stamps.
     */
    private function failWith(object $message, \Throwable $error, string $transport): void
    {
        self::getContainer()->get('messenger.transport.failed')->send(new Envelope($message, [new SentToFailureTransportStamp($transport), ErrorDetailsStamp::create($error), new RedeliveryStamp(0)]));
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
}
