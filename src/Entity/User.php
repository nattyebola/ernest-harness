<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use App\Theme\Themes;
use App\Voice\SpeechAutoplay;
use App\Voice\TranscriptionAction;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

use function Symfony\Component\Clock\now;
use function Symfony\Component\String\u;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[UniqueEntity('email', message: 'user.email.taken')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    public const array LOCALES = ['en', 'fr'];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private string $email = '';

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = [];

    /** Hashed password (never in clear text). */
    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 5)]
    #[Assert\Choice(choices: self::LOCALES)]
    private string $locale = 'en';

    #[ORM\Column(length: 64)]
    #[Assert\NotBlank]
    #[Assert\Timezone]
    private string $timezone = 'UTC';

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    /** Look chosen in the preferences: a Bootswatch theme (Themes::ALL), null for the default (follows the system). */
    #[ORM\Column(length: 32, nullable: true)]
    #[Assert\Choice(choices: Themes::ALL)]
    private ?string $theme = null;

    /**
     * Model access exceptions decided by an admin: model name => allowed or not.
     * A missing model follows the default rule (local allowed, online refused): see ModelAvailability.
     *
     * @var array<string, bool>
     */
    #[ORM\Column(options: ['default' => '{}'])]
    private array $modelAccess = [];

    /**
     * Shares of the instance's monthly token envelope (App\Sharing\Sharing): 1 by default, equal parts for
     * everyone; 2 = twice as much as an account with 1; 0 = no paid model call.
     */
    #[ORM\Column(options: ['default' => 1])]
    #[Assert\PositiveOrZero]
    private int $tokenShares = 1;

    /**
     * Voice the account's answers are read with, among the speech connector's; null, or a voice the connector no
     * longer has (another model chosen by an admin): the connector's default voice (AccountSpeech::voiceOf()).
     */
    #[ORM\Column(length: Connector::VOICE_LENGTH, nullable: true)]
    private ?string $voice = null;

    #[ORM\Column(length: 16, enumType: SpeechAutoplay::class, options: ['default' => 'microphone'])]
    private SpeechAutoplay $speechAutoplay = SpeechAutoplay::Microphone;

    #[ORM\Column(length: 16, enumType: TranscriptionAction::class, options: ['default' => 'send'])]
    private TranscriptionAction $transcriptionAction = TranscriptionAction::Send;

    /**
     * Raised by every reset link created or used: signed into the links (security.yaml, signature_properties), so the
     * links before it are void. Single use without a cache to lose, and a new link cancels the one before.
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $resetLinkVersion = 0;

    public function __construct()
    {
        $this->createdAt = now();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): void
    {
        $this->email = u($email)->trim()->lower()->toString();
    }

    public function getUserIdentifier(): string
    {
        \assert('' !== $this->email);

        return $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, 'ROLE_USER']));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): void
    {
        $this->roles = array_values(array_diff($roles, ['ROLE_USER']));
    }

    public function isAdmin(): bool
    {
        return \in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function setAdmin(bool $admin): void
    {
        $this->setRoles($admin ? ['ROLE_ADMIN'] : []);
    }

    public function getResetLinkVersion(): int
    {
        return $this->resetLinkVersion;
    }

    public function voidResetLinks(): void
    {
        ++$this->resetLinkVersion;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $hashedPassword): void
    {
        $this->password = $hashedPassword;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function setLocale(string $locale): void
    {
        $this->locale = $locale;
    }

    public function getTheme(): ?string
    {
        return $this->theme;
    }

    public function setTheme(?string $theme): void
    {
        $this->theme = $theme;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function setTimezone(string $timezone): void
    {
        $this->timezone = $timezone;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function modelAccess(string $model): ?bool
    {
        return $this->modelAccess[$model] ?? null;
    }

    /**
     * @param array<string, bool> $access
     */
    public function setModelAccess(array $access): void
    {
        $this->modelAccess = $access;
    }

    /** Forgets a deleted connector, so that no grant outlives it (see Connectors::delete()). */
    public function forgetModel(string $model): void
    {
        unset($this->modelAccess[$model]);
    }

    public function getTokenShares(): int
    {
        return $this->tokenShares;
    }

    public function setTokenShares(int $shares): void
    {
        $this->tokenShares = $shares;
    }

    public function getVoice(): ?string
    {
        return $this->voice;
    }

    public function setVoice(?string $voice): void
    {
        $this->voice = null === $voice || '' === trim($voice) ? null : trim($voice);
    }

    public function getSpeechAutoplay(): SpeechAutoplay
    {
        return $this->speechAutoplay;
    }

    public function setSpeechAutoplay(SpeechAutoplay $autoplay): void
    {
        $this->speechAutoplay = $autoplay;
    }

    public function getTranscriptionAction(): TranscriptionAction
    {
        return $this->transcriptionAction;
    }

    public function setTranscriptionAction(TranscriptionAction $action): void
    {
        $this->transcriptionAction = $action;
    }
}
