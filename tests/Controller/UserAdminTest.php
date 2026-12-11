<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\Repository\UserRepository;
use App\User\LastAdministratorException;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Account page in the web admin: the administrator role (the last administrator keeps it).
 */
final class UserAdminTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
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

    private function isAdmin(string $email): bool
    {
        // The rejected form left its change on the managed entity: read the database, not the identity map.
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail($email);
        self::assertInstanceOf(User::class, $user);

        return $user->isAdmin();
    }

    public function testTheLastAdministratorCannotLoseTheRole(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $this->client->loginUser($admin);

        $form = $this->createLiveComponent('UserForm', ['initialFormData' => $admin], $this->client);
        $this->client->catchExceptions(true);
        $form->submitForm(['user_admin' => ['admin' => false]], 'save');

        self::assertResponseStatusCodeSame(422);
        self::assertAnySelectorTextContains('.invalid-feedback', 'This is the last administrator account');
        self::assertTrue($this->isAdmin('admin@example.com'), 'The role stays in the database.');
    }

    public function testAnAdministratorCanBeDemotedWhenAnotherRemains(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $other = $this->user('autre-admin@example.com', admin: true);
        $this->client->loginUser($admin);

        $this->createLiveComponent('UserForm', ['initialFormData' => $other], $this->client)
            ->submitForm(['user_admin' => ['admin' => false]], 'save');

        self::assertResponseRedirects('/admin/users');
        self::assertFalse($this->isAdmin('autre-admin@example.com'));
    }

    public function testTwoAdministratorsDemotedAtOnceLeaveOne(): void
    {
        // Both forms counted two administrators before either was saved: the save itself counts again.
        $first = $this->user('admin@example.com', admin: true);
        $second = $this->user('autre-admin@example.com', admin: true);
        $users = self::getContainer()->get(UserManager::class);
        $first->setAdmin(false);
        $users->save($first);

        $second->setAdmin(false);
        try {
            $users->save($second);
            self::fail('The second demotion must be refused.');
        } catch (LastAdministratorException) {
        }

        self::assertSame([false, true], [$this->isAdmin('admin@example.com'), $this->isAdmin('autre-admin@example.com')]);
    }

    public function testAnAccountThatWasNotAdministratorCanStillBeSavedWithoutTheRole(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($admin);

        $this->createLiveComponent('UserForm', ['initialFormData' => $paul], $this->client)->call('save');

        self::assertResponseRedirects('/admin/users');
        self::assertFalse($this->isAdmin('paul@example.com'));
    }

    public function testSavingAnAccountDeletedMeanwhileDoesNotBringItBack(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($admin);
        $form = $this->createLiveComponent('UserForm', ['initialFormData' => $paul], $this->client);

        // The page is open (the component is mounted lazily, on first use).
        $form->render();
        // Deleted in another tab while this form stays open.
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $deleted = $entityManager->find(User::class, $paul->getId());
        self::assertInstanceOf(User::class, $deleted);
        $entityManager->remove($deleted);
        $entityManager->flush();
        $entityManager->clear();
        $this->client->catchExceptions(true);
        $form->submitForm(['user_admin' => ['email' => 'paul@example.com', 'plainPassword' => 'un-mot-de-passe-solide']], 'save');

        self::assertResponseStatusCodeSame(404);
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('paul@example.com'));
    }

    /**
     * A re-render (typing, before "Save") writes the typed values into the managed User, unvalidated: nothing in the
     * render may flush them (a tripwire rather than a DTO).
     */
    public function testARenderBeforeSaveStoresNothing(): void
    {
        $admin = $this->user('admin@example.com', admin: true);
        $paul = $this->user('paul@example.com');
        $this->client->loginUser($admin);

        $this->createLiveComponent('UserForm', ['initialFormData' => $paul], $this->client)
            ->submitForm(['user_admin' => ['email' => 'pierre@example.com', 'admin' => true]]);
        self::assertResponseIsSuccessful();

        self::assertFalse($this->isAdmin('paul@example.com'), 'Stored by "Save" only.');
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('pierre@example.com'));
    }
}
