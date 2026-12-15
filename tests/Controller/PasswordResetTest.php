<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Twig\Components\PasswordResetLink;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * An admin creates a reset link (Symfony's login link, 5 hours, once) and hands it
 * over; opened, it lets the account choose a new password without the former one. A new account may be created without
 * a password, so that nobody chooses one in its place.
 */
final class PasswordResetTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    public function testANewAccountWithoutAPasswordChoosesItsOwnThroughTheLink(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $this->client->loginUser($admin);
        $this->createLiveComponent('UserForm', [], $this->client)->submitForm(['user_admin' => [
            'email' => 'lea@example.com',
            'locale' => 'fr',
            'timezone' => 'Europe/Paris',
        ]], 'save');
        $lea = $this->account('lea@example.com');
        self::assertResponseRedirects('/admin/users/'.$lea->getId().'/edit');
        self::assertNotSame('', $lea->getPassword(), 'A random password nobody knows.');

        $this->client->request('GET', '/admin/users/'.$lea->getId().'/edit');
        self::assertSelectorExists('[data-live-name-value="PasswordResetLink"]');
        $link = $this->createLink($lea);

        // The user, on another device: opening the link uses nothing up (a messaging app's preview does the same).
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $link);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('form[method="post"] button', 'Choose a new password');

        // The button: logged in, straight to the password, without the former one.
        $this->client->request('POST', $link);
        self::assertResponseRedirects('/profile/password');
        $this->client->followRedirect();
        self::assertSelectorNotExists('input[name="change_password[currentPassword]"]');
        self::assertSelectorExists('.alert-info');
        $this->createLiveComponent('PasswordForm', [], $this->client)->submitForm(['change_password' => ['newPassword' => [
            'first' => 'mon-propre-mot-de-passe',
            'second' => 'mon-propre-mot-de-passe',
        ]]], 'change');
        self::assertResponseRedirects('/profile/password');

        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->account('lea@example.com'), 'mon-propre-mot-de-passe'));

        // Used once, and void now that the password changed.
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $link);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('#login-error');
    }

    public function testTheFormerPasswordIsAskedAgainOutsideTheLink(): void
    {
        $this->client->loginUser($this->user('paul@example.com'));

        $this->client->request('GET', '/profile/password');

        self::assertSelectorExists('input[name="change_password[currentPassword]"]');
        self::assertSelectorNotExists('.alert-info');
    }

    public function testAnotherAccountLoggingInDoesNotInheritTheReset(): void
    {
        $paul = $this->user('paul@example.com');
        $this->user('zoe@example.com');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $link = $this->createLink($paul);
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $link);
        $this->client->followRedirect();
        self::assertSelectorNotExists('input[name="change_password[currentPassword]"]');

        // Zoe logs in, in the same browser and session, while Paul's 15 minutes still run.
        $this->client->request('POST', '/login', ['_username' => 'zoe@example.com', '_password' => 'un-mot-de-passe-solide', '_csrf_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects('/');

        $this->client->request('GET', '/profile/password');
        self::assertSelectorExists('input[name="change_password[currentPassword]"]');
        self::assertSelectorNotExists('.alert-info');
        $form = $this->createLiveComponent('PasswordForm', [], $this->client);
        $this->client->catchExceptions(true);
        $form->submitForm(['change_password' => ['newPassword' => [
            'first' => 'choisi-sans-l-ancien',
            'second' => 'choisi-sans-l-ancien',
        ]]], 'change');
        self::assertResponseStatusCodeSame(422);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($this->account('zoe@example.com'), 'un-mot-de-passe-solide'));
    }

    public function testALinkIsUsedOnlyOnce(): void
    {
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $link = $this->createLink($paul);
        $this->client->getCookieJar()->clear();

        $this->client->request('POST', $link);
        self::assertResponseRedirects('/profile/password');

        // Paul does not choose a password: the link still cannot serve twice.
        $this->client->getCookieJar()->clear();
        $this->client->request('POST', $link);
        self::assertResponseRedirects('/login');
    }

    public function testANewLinkVoidsTheOneBefore(): void
    {
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($this->user('admin@example.com', admin: true));
        $first = $this->createLink($paul);
        $second = $this->createLink($paul);
        $this->client->getCookieJar()->clear();

        $this->client->request('POST', $first);
        self::assertResponseRedirects('/login');
        $this->client->request('POST', $second);
        self::assertResponseRedirects('/profile/password');
    }

    private function createLink(User $user): string
    {
        $component = $this->createLiveComponent('PasswordResetLink', ['user' => $user], $this->client);
        $component->call('create');
        self::assertStringContainsString('Copy the link', $component->render()->toString());
        $state = $component->component();
        self::assertInstanceOf(PasswordResetLink::class, $state);
        self::assertNotNull($state->link);
        self::assertNotNull($state->expiresAt);
        self::assertEqualsWithDelta(time() + 5 * 3600, $state->expiresAt->getTimestamp(), 5, '5 hours.');

        return $state->link;
    }

    private function account(string $email): User
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);

        return $user;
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
