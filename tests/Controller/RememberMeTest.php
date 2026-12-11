<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\User\UserManager;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Staying logged in for a month: the session ends after a day idle, the remember-me cookie
 * logs the account in again (config/packages/security.yaml).
 */
final class RememberMeTest extends WebTestCase
{
    private const string PASSWORD = 'un-mot-de-passe-solide';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testLoggingInKeepsTheAccountForAMonth(): void
    {
        $this->user('lea@example.test');

        $cookie = $this->logIn('lea@example.test');

        $expires = $cookie->getExpiresTime();
        self::assertNotNull($expires);
        self::assertEqualsWithDelta(time() + 30 * 86400, (int) $expires, 60);
        self::assertTrue($cookie->isHttpOnly());
    }

    public function testTheCookieAloneLogsInAgainOnceTheSessionIsGone(): void
    {
        $this->user('lea@example.test', 'fr');
        $cookie = $this->logIn('lea@example.test');
        $this->forgetEverythingBut($cookie);

        $crawler = $this->client->request('GET', '/profile');

        self::assertResponseIsSuccessful();
        // The account's language comes back with it (UserLocaleListener on LoginSuccessEvent).
        self::assertSame('fr', $crawler->filter('html')->attr('lang'));
    }

    public function testAChangedPasswordEndsIt(): void
    {
        $this->user('lea@example.test');
        $cookie = $this->logIn('lea@example.test');
        // The browser's requests rebooted the kernel: the account is read again from this kernel's entity manager.
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'lea@example.test']);
        self::assertNotNull($user);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'un-autre-mot-de-passe');
        $users->save($user);
        $this->forgetEverythingBut($cookie);

        $this->client->request('GET', '/profile');

        self::assertResponseRedirects('http://localhost/login');
    }

    public function testLoggingOutRemovesIt(): void
    {
        $this->user('lea@example.test');
        $this->logIn('lea@example.test');
        $crawler = $this->client->request('GET', '/profile');
        $token = $crawler->filter('form[action="/logout"] input[name="_csrf_token"]')->attr('value');

        $this->client->request('POST', '/logout', ['_csrf_token' => $token]);

        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'));
    }

    private function logIn(string $email): Cookie
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form')->form(['_username' => $email, '_password' => self::PASSWORD]);
        $this->client->submit($form);
        self::assertResponseRedirects();

        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie, 'Logging in sets the remember-me cookie, without a checkbox.');

        return $cookie;
    }

    /** What a browser holds once its session is gone: the remember-me cookie only. */
    private function forgetEverythingBut(Cookie $cookie): void
    {
        $jar = $this->client->getCookieJar();
        $jar->clear();
        $jar->set($cookie);
    }

    private function user(string $email, string $locale = 'en'): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale($locale);
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, self::PASSWORD);
        $users->save($user);

        return $user;
    }
}
