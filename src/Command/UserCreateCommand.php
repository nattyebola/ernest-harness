<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\User;
use App\User\UserManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * The only way to create the first account (no public sign-up).
 */
#[AsCommand(name: 'app:user:create', description: 'Creates a user account (the password is asked without echo)')]
final readonly class UserCreateCommand
{
    public function __construct(
        private UserManager $users,
        private ValidatorInterface $validator,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Email address (login)')] string $email,
        #[Option(description: 'Grants the administrator role')] bool $admin = false,
        #[Option(description: 'Language: en or fr')] string $locale = 'en',
        #[Option(description: 'IANA time zone, e.g. Europe/Paris')] string $timezone = 'UTC',
    ): int {
        $user = new User();
        $user->setEmail($email);
        $user->setAdmin($admin);
        $user->setLocale($locale);
        $user->setTimezone($timezone);

        // Hidden input: the password shows up neither on screen nor in the shell history.
        $password = $io->askQuestion(new Question('Password')->setHidden(true)->setHiddenFallback(false));
        $password = \is_string($password) ? $password : '';

        $violations = [...$this->validator->validate($user), ...$this->validator->validate($password, new Length(min: UserManager::MIN_PASSWORD_LENGTH))];
        if ([] !== $violations) {
            $io->error(array_map(static fn ($violation): string => $violation->getPropertyPath().': '.$violation->getMessage(), $violations));

            return Command::FAILURE;
        }

        $this->users->changePassword($user, $password);
        $this->users->save($user);
        $io->success(\sprintf('Account %s created%s.', $user->getEmail(), $admin ? ' (administrator)' : ''));

        return Command::SUCCESS;
    }
}
