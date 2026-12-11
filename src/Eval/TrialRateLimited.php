<?php

declare(strict_types=1);

namespace App\Eval;

use Symfony\AI\Platform\Exception\RateLimitExceededException;

/**
 * A trial stopped by the provider's rate limit (429, retries of OpenRouterRateLimitedClient spent): it says nothing
 * about the model, so it is not recorded. The caller runs it again later or stops the series (EvalSeries::RATE_LIMITED).
 */
final class TrialRateLimited extends \RuntimeException
{
    public static function in(\Throwable $error): ?self
    {
        for ($e = $error; $e instanceof \Throwable; $e = $e->getPrevious()) {
            if ($e instanceof RateLimitExceededException) {
                return new self($e->getMessage(), 0, $error);
            }
        }

        return null;
    }
}
