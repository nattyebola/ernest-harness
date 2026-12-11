<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\User;
use App\User\UserManager;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The admin Live Components carry #[IsGranted('ROLE_ADMIN')]: their Live requests go to /_components, outside the
 * /admin access rule, and each one runs the component as a controller, so the attribute is what refuses them.
 */
final class AdminComponentsAccessTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    /**
     * @return iterable<string, array{string}>
     */
    public static function components(): iterable
    {
        foreach (['ConnectorList', 'VoiceConnectorList', 'OpenRouterCatalog', 'EvalLauncher', 'EvalSeriesList', 'SharingForm', 'SystemPromptForm', 'UserForm', 'PasswordResetLink'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('components')]
    public function testALiveRequestOfANonAdminIsRefused(string $name): void
    {
        $client = self::createClient();
        $client->loginUser($this->user('paul@example.com', admin: false));
        $component = $this->createLiveComponent($name, [], $client);

        // Refused by IsGrantedAttributeListener, before any action or render.
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessageIsOrContains('ROLE_ADMIN');
        $component->refresh();
    }

    #[DataProvider('components')]
    public function testALiveRequestOfAnAdminRenders(string $name): void
    {
        $client = self::createClient();
        $client->loginUser($this->user('admin@example.com', admin: true));

        $this->createLiveComponent($name, [], $client)->refresh();

        self::assertResponseIsSuccessful();
    }

    private function user(string $email, bool $admin): User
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
