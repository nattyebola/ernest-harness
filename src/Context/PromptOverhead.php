<?php

declare(strict_types=1);

namespace App\Context;

use App\Clock\LocalizedDate;
use App\Model\ModelSelection;
use App\SystemPrompt\SystemPrompts;
use App\Workspace\Library;
use App\Workspace\PathGuard;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What every model call sends besides the conversation: the resolved system prompt,
 * the tool definitions and the context the input processors add to the last question (library, clock, work directory,
 * terminal). The compactor counts it, so that the threshold compares what is really sent.
 *
 * Read outside a turn as well (the composer's "Context"): the system prompt is the one the conversation's model would
 * get in the conversation's language, the clock line is written for now.
 */
final readonly class PromptOverhead
{
    public function __construct(
        private SystemPrompts $prompts,
        private ModelSelection $selection,
        private TranslatorInterface $translator,
        private LocaleSwitcher $localeSwitcher,
        private ClockInterface $clock,
        private Library $library,
        // Both agents share the same tool list (ai.yaml, &assistant_tools).
        #[Autowire(service: 'ai.toolbox.open_router')]
        private ToolboxInterface $toolbox,
        #[Autowire(env: 'APP_TIMEZONE')]
        private string $defaultTimezone,
    ) {
    }

    public function of(MessageBag $conversation, ?string $model): string
    {
        $locale = $conversation->getMetadata()->get(ConversationPreferences::LOCALE);
        $locale = \is_string($locale) && '' !== $locale ? $locale : $this->translator->getLocale();
        $connector = null !== $model ? $this->selection->connectorFor($model) : $this->selection->connector();
        $timezone = ConversationPreferences::timezone($conversation, $this->defaultTimezone);
        $library = $this->library->outline();

        return implode("\n", [
            $this->prompts->effective($connector, $locale),
            // The tool definitions are translated in the current locale (TranslatedToolbox).
            $this->localeSwitcher->runWithLocale($locale, $this->tools(...)),
            [] === $library ? '' : $this->translator->trans('context.library', ['documents' => implode("\n", $library)], 'prompts', $locale),
            $this->translator->trans('context.clock', [
                'date' => LocalizedDate::format($this->clock->now()->setTimezone(new \DateTimeZone($timezone)), $locale),
                'timezone' => $timezone,
            ], 'prompts', $locale),
            $this->translator->trans('context.workdir', ['path' => PathGuard::SCRATCH], 'prompts', $locale),
            $this->translator->trans('context.terminal', [], 'prompts', $locale),
        ]);
    }

    /**
     * The tool definitions as the request carries them, outside the messages: name, description, JSON schema.
     */
    public function tools(): string
    {
        return json_encode(array_map(static fn (Tool $tool): array => [
            'name' => $tool->getName(),
            'description' => $tool->getDescription(),
            'parameters' => $tool->getParameters(),
        ], $this->toolbox->getTools()), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }
}
