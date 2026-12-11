<?php

declare(strict_types=1);

namespace App\Context;

use App\Clock\LocalizedDate;
use Symfony\AI\Agent\Attribute\AsInputProcessor;
use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Context injection: the user's date and time, appended to the last user message.
 *
 * Why not in the system prompt? It would change on every call and break the provider's prefix cache
 * (the whole start of the prompt would be billed again). Here, only the last message changes.
 * Runs last (priority -60) and only modifies the copy that is sent: the stored history stays raw.
 */
// No target agent: applies to every agent in ai.yaml, hence to any model added to the catalog.
#[AsInputProcessor(priority: -60)]
final readonly class ClockContextInputProcessor implements InputProcessorInterface
{
    public function __construct(
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        // Default timezone, when the conversation carries none (console without --user).
        #[Autowire(env: 'APP_TIMEZONE')]
        private string $defaultTimezone,
    ) {
    }

    public function processInput(Input $input): void
    {
        $bag = $input->getMessageBag();
        $last = array_find(array_reverse($bag->getMessages()), fn ($message): bool => $message instanceof UserMessage);
        if (null === $last) {
            return;
        }

        $timezone = ConversationPreferences::timezone($bag, $this->defaultTimezone);
        $now = $this->clock->now()->setTimezone(new \DateTimeZone($timezone));
        $context = new Text("\n\n".$this->translator->trans('context.clock', [
            'date' => LocalizedDate::format($now, $this->translator->getLocale()),
            'timezone' => $timezone,
        ], 'prompts'));

        $input->setMessageBag($bag->replace($last->getId(), Message::ofUser(...[...$last->getContent(), $context])));
    }
}
