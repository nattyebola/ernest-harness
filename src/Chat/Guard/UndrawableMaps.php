<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use App\Map\MapRequest;
use App\Markdown\Block\MapBlock;
use App\Markdown\TextSegments;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guard: a ```map block of the answer cannot be drawn as written, unreadable or naming places the atlas does not know.
 *
 * Even strong models often write maps that cannot be drawn (evals/cartes.feature), although the system prompt asks for
 * coordinates: towns and natural regions named without them
 * (Seyssel, Palos, Camargue), steps of a line never given as points, an `area:` naming a region instead of its corners.
 * The model fixes it once told which places or which line, whatever its habits: the harness retries the turn once.
 */
#[AsTaggedItem(self::NAME, priority: 5)]
final readonly class UndrawableMaps implements AnswerGuard
{
    public const string NAME = 'undrawable_maps';

    public function __construct(
        private TextSegments $segments,
        private MapBlock $maps,
        private TranslatorInterface $translator,
    ) {
    }

    public function check(GuardedTurn $turn): ?GuardRetry
    {
        $problems = [];
        $details = [];
        $missing = [];
        foreach ($this->segments->codesOf($turn->text, MapBlock::LANGUAGE) as $code) {
            $unreadable = MapRequest::problems($code);
            if ([] !== $unreadable) {
                // The lines of one fault together, so that its explanation is given once
                $byFault = [];
                foreach ($unreadable as $problem) {
                    $byFault[$problem->fault->value] ??= [];
                    if (null !== $problem->line) {
                        $byFault[$problem->fault->value][] = $this->translator->trans('agent.retry.quoted_line', ['line' => $problem->line], 'prompts');
                    }
                    $details[] = $problem->fault->value.(null === $problem->line ? '' : ': '.$problem->line);
                }
                foreach ($byFault as $fault => $lines) {
                    $problems[] = $this->translator->trans('agent.retry.map_unreadable', [
                        'fault' => $fault,
                        'lines' => implode(', ', $lines),
                        'count' => \count($lines),
                        'max_points' => MapRequest::MAX_POINTS,
                        'max_shapes' => MapRequest::MAX_SHAPES,
                        'max_highlighted' => MapRequest::MAX_HIGHLIGHTED,
                    ], 'prompts');
                }
                continue;
            }
            // Drawn once here, then read from the cache when the page shows the answer (same code, same locale).
            array_push($missing, ...$this->maps->read($code)->missing);
        }
        $missing = array_values(array_unique($missing));
        if ([] !== $missing) {
            $problems[] = $this->translator->trans('agent.retry.map_places', ['places' => implode(', ', $missing)], 'prompts');
            array_push($details, ...$missing);
        }
        if ([] === $problems) {
            return null;
        }

        return new GuardRetry($this->translator->trans('agent.retry.undrawable_maps', ['problems' => implode("\n", $problems)], 'prompts'), $details);
    }
}
