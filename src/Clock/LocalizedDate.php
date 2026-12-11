<?php

declare(strict_types=1);

namespace App\Clock;

/**
 * Human-readable date in the requested language ("mercredi 25 novembre 2026, 11:42", "Wednesday 25 November 2026, 11:42").
 */
final class LocalizedDate
{
    public static function format(\DateTimeImmutable $date, string $locale): string
    {
        $formatter = new \IntlDateFormatter($locale, \IntlDateFormatter::FULL, \IntlDateFormatter::NONE, $date->getTimezone(), pattern: 'EEEE d MMMM y, HH:mm');

        return (string) $formatter->format($date);
    }
}
