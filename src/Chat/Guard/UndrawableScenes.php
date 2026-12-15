<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use App\Markdown\Block\SceneBlock;
use App\Markdown\TextSegments;
use App\Scene\SceneRequest;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guard: a ```scene block of the answer cannot be drawn as written (SceneRequest::problems(): every line at fault and why).
 *
 * A model may invent a shape (`ring:`) or orbit an object by a name it had written otherwise; told which line and why,
 * the model fixes it: the harness retries the turn once, like UndrawableMaps, rather than drawing an approximate scene.
 */
#[AsTaggedItem(self::NAME, priority: 4)]
final readonly class UndrawableScenes implements AnswerGuard
{
    public const string NAME = 'undrawable_scenes';

    public function __construct(
        private TextSegments $segments,
        private TranslatorInterface $translator,
    ) {
    }

    public function check(GuardedTurn $turn): ?GuardRetry
    {
        $problems = [];
        $details = [];
        foreach ($this->segments->codesOf($turn->text, SceneBlock::LANGUAGE) as $code) {
            // The lines of one fault together, so that its explanation is given once
            $byFault = [];
            foreach (SceneRequest::problems($code) as $problem) {
                $byFault[$problem->fault->value] ??= [];
                if (null !== $problem->line) {
                    $byFault[$problem->fault->value][] = $this->translator->trans('agent.retry.quoted_line', ['line' => $problem->line], 'prompts');
                }
                $details[] = $problem->fault->value.(null === $problem->line ? '' : ': '.$problem->line);
            }
            foreach ($byFault as $fault => $lines) {
                $problems[] = $this->translator->trans('agent.retry.scene_unreadable', [
                    'fault' => $fault,
                    'lines' => implode(', ', $lines),
                    'count' => \count($lines),
                    'max_objects' => SceneRequest::MAX_OBJECTS,
                    'min_repetition' => SceneRequest::MIN_REPETITION,
                ], 'prompts');
            }
        }
        if ([] === $problems) {
            return null;
        }

        return new GuardRetry($this->translator->trans('agent.retry.undrawable_scenes', ['problems' => implode("\n", $problems)], 'prompts'), $details);
    }
}
