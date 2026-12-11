<?php

declare(strict_types=1);

namespace App\Context;

use App\Attachment\ReadableKinds;
use Psr\Log\LoggerInterface;
use Symfony\AI\Platform\Event\InvocationEvent;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

/**
 * Before EVERY model call (not only at the start of a turn, like the InputProcessors): if the context exceeds
 * the compaction threshold, the oldest tool results are evicted from what is sent to the model.
 */
#[AsEventListener]
final readonly class ToolResultEvictionListener
{
    public function __construct(
        private ToolResultEviction $eviction,
        private ContextWindows $windows,
        #[Autowire(param: 'app.compaction_threshold')]
        private float $threshold,
        #[Target('agent')]
        private LoggerInterface $logger,
        // Null in the unit tests that use no OpenRouter model (as ContextWindows).
        private ?ReadableKinds $readable = null,
        // Null in the unit tests that count the messages alone.
        private ?PromptOverhead $overhead = null,
        // Null in the unit tests that estimate at the default ratio.
        private ?TokenCalibration $calibration = null,
    ) {
    }

    public function __invoke(InvocationEvent $event): void
    {
        $input = $event->getInput();
        if (!$input instanceof MessageBag) {
            return;
        }

        $model = $event->getModel()->getName();
        // The bag already holds the system prompt and the injected context; the tool definitions travel beside it.
        // Counted from the conversation's last call (the previous round of this turn, mostly) plus what came since.
        $id = $input->getId();
        $calibration = $this->calibration?->of($id instanceof Uuid ? $id : null, $model) ?? new Calibration();
        $fitted = $this->eviction->fitBag($input, (int) ($this->windows->of($model) * $this->threshold), $this->readable?->ofCalledModel($model) ?? [], $this->overhead?->tools() ?? '', $calibration);
        if ($fitted !== $input) {
            $this->logger->info('Context above the threshold mid-turn: old tool results evicted from the model call.');
            $event->setInput($fitted);
        }
    }
}
