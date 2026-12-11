<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Action: like Ask, with the question in quotes on the step's line.
 */
#[AsTaggedItem('ask_inline')]
final readonly class AskInline implements EvalStep
{
    public function __construct(
        private Ask $ask,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        return $this->ask->run($trial, $arguments, null);
    }
}
