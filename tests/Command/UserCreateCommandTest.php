<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class UserCreateCommandTest extends KernelTestCase
{
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->tester = new CommandTester(new Application(self::bootKernel())->find('app:user:create'));
    }

    public function testCreatesAnAdminWithHashedPassword(): void
    {
        $this->tester->setInputs(['un-mot-de-passe-solide']);
        $this->tester->execute(['email' => 'Admin@Example.com', '--admin' => true, '--locale' => 'fr', '--timezone' => 'Europe/Paris']);

        $this->tester->assertCommandIsSuccessful();
        $user = self::getContainer()->get(UserRepository::class)->findOneByEmail('admin@example.com');
        self::assertNotNull($user);
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertSame('fr', $user->getLocale());
        self::assertStringStartsNotWith('un-mot', $user->getPassword());
    }

    public function testRefusesShortPasswordAndInvalidTimezone(): void
    {
        $this->tester->setInputs(['court']);
        $this->tester->execute(['email' => 'x@example.com', '--timezone' => 'Lune/Base']);

        self::assertSame(Command::FAILURE, $this->tester->getStatusCode());
        self::assertNull(self::getContainer()->get(UserRepository::class)->findOneByEmail('x@example.com'));
    }
}
