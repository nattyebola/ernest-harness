<?php

declare(strict_types=1);

namespace App\SystemPrompt;

use App\Entity\Connector;
use App\Entity\SystemPrompt;
use App\Model\ModelChoice;
use App\Repository\ConnectorRepository;
use App\Repository\SystemPromptSettingRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Which system prompt a call gets, in the call's language, the first that applies:
 *
 *  1. the prompts an eval series froze when it was queued (ModelChoice::freezeSystemPrompts());
 *  2. the connector's override (admin section "System prompt", one page per connector);
 *  3. the global override (page "System prompt");
 *  4. the translated default, agent.assistant.system, which symfony/ai's own processor adds.
 *
 * A language without text in an override takes the next level. An empty prompt is not offered.
 *
 * The admins' additional instructions (page "System prompt") follow the prompt of levels 2 to 4, whichever applies:
 * they need no copy of the default, which keeps following Ernest's updates. A series freezes its own apart from its
 * prompts: the admins', none, or those a scenario gives (AdditionsFrom).
 */
final readonly class SystemPrompts
{
    public const string DEFAULT_KEY = 'agent.assistant.system';

    /**
     * @param list<string> $locales the harness's languages (framework.enabled_locales)
     */
    public function __construct(
        private SystemPromptSettingRepository $settings,
        private ConnectorRepository $connectors,
        private ModelChoice $choice,
        private TranslatorInterface $translator,
        private Connection $connection,
        private ClockInterface $clock,
        #[Autowire(param: 'kernel.enabled_locales')]
        private array $locales,
    ) {
    }

    /**
     * @return list<string>
     */
    public function locales(): array
    {
        return $this->locales;
    }

    /**
     * The text sent instead of the default for this connector and language, additional instructions included; null:
     * the default applies as it is.
     */
    public function override(?string $connector, string $locale): ?string
    {
        // A language the series did not freeze (its text gone, or added since) gets the current prompt (texts()).
        $text = $this->choice->systemPrompts()[$locale] ?? $this->replacement($connector, $locale);
        $additions = $this->choice->additions();
        $addition = null === $additions ? $this->settings->current()?->additionFor($locale) : $additions[$locale] ?? null;

        return null === $addition ? $text : ($text ?? $this->default($locale))."\n\n".$addition;
    }

    /**
     * The override of levels 2 and 3, without the additional instructions; null: the default applies.
     */
    private function replacement(?string $connector, string $locale): ?string
    {
        return $this->connectorOverride($connector, $locale) ?? $this->globalOverride($locale);
    }

    /**
     * The text the model gets for this connector and language, override or default.
     */
    public function effective(?string $connector, string $locale): string
    {
        return $this->override($connector, $locale) ?? $this->default($locale);
    }

    /**
     * The global override for this language; null: the default.
     */
    public function globalOverride(string $locale): ?string
    {
        return $this->settings->current()?->getSystemPrompt()->textFor($locale);
    }

    public function default(string $locale): string
    {
        return $this->translator->trans(self::DEFAULT_KEY, [], 'prompts', $locale);
    }

    /**
     * What the connector's page shows when its own override does not apply: "global" or "default" for this language.
     */
    public function inheritedFrom(string $locale): string
    {
        return null === $this->globalOverride($locale) ? 'default' : 'global';
    }

    /**
     * The prompts a new eval series freezes, one per language, without the additional instructions
     * (freezeAdditions()): locale => hash of the text, kept by remember().
     *
     * @return array<string, string>
     */
    public function freeze(string $connector): array
    {
        $hashes = [];
        foreach ($this->locales as $locale) {
            $hashes[$locale] = $this->remember($this->replacement($connector, $locale) ?? $this->default($locale));
        }

        return $hashes;
    }

    /**
     * The admins' additional instructions a new eval series freezes: locale => hash; a language without any is left out.
     *
     * @return array<string, string>
     */
    public function freezeAdditions(): array
    {
        $hashes = [];
        foreach ($this->locales as $locale) {
            $addition = $this->settings->current()?->additionFor($locale);
            if (null !== $addition) {
                $hashes[$locale] = $this->remember($addition);
            }
        }

        return $hashes;
    }

    /**
     * Whether an admin wrote additional instructions, in any language.
     */
    public function hasAdditions(): bool
    {
        return array_any($this->locales, fn (string $locale): bool => null !== $this->settings->current()?->additionFor($locale));
    }

    /**
     * The texts of frozen hashes (an eval series'): locale => text. A hash whose text was not kept is left out: that
     * language then gets the current prompt.
     *
     * @param array<string, string> $hashes locale => hash
     *
     * @return array<string, string>
     */
    public function texts(array $hashes): array
    {
        if ([] === $hashes) {
            return [];
        }
        /** @var array<string, string> $byHash */
        $byHash = $this->connection->fetchAllKeyValue(
            'SELECT hash, text FROM system_prompt WHERE hash IN (?)',
            [array_values(array_unique($hashes))],
            [ArrayParameterType::STRING],
        );

        return array_filter(array_map(static fn (string $hash): ?string => $byHash[$hash] ?? null, $hashes), static fn (?string $text): bool => null !== $text);
    }

    /**
     * The text of a hash; null when it was not kept.
     */
    public function text(string $hash): ?string
    {
        $text = $this->connection->fetchOne('SELECT text FROM system_prompt WHERE hash = ?', [$hash]);

        return \is_string($text) ? $text : null;
    }

    /**
     * Keeps the text under its hash (once) and returns the hash.
     *
     * Through DBAL rather than the entity manager: two processes (worker, console) may keep the same text at once, and
     * the unique violation that follows would close the entity manager of a long-running worker.
     */
    public function remember(string $text): string
    {
        $hash = SystemPrompt::hashOf($text);
        if (false !== $this->connection->fetchOne('SELECT 1 FROM system_prompt WHERE hash = ?', [$hash])) {
            return $hash;
        }
        try {
            $this->connection->insert('system_prompt', ['hash' => $hash, 'text' => $text, 'created_at' => $this->clock->now()], ['created_at' => Types::DATETIMETZ_IMMUTABLE]);
        } catch (UniqueConstraintViolationException) {
            // Kept by another process meanwhile: same text, same hash.
        }

        return $hash;
    }

    private function connectorOverride(?string $key, string $locale): ?string
    {
        $connector = null === $key ? null : $this->connectors->findByKey($key);

        return $connector instanceof Connector ? $connector->getSystemPrompt()->textFor($locale) : null;
    }
}
