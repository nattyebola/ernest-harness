<?php

declare(strict_types=1);

namespace App\Twig;

use Psr\Clock\ClockInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFilter;

/**
 * A date as one would say it (conversation list): "today at 14:12", "yesterday at 18:05", the
 * weekday within the last week, "28 November" within the year, "28 November 2025" before, in the account's time zone and
 * the page's language. Never "5 minutes ago": the list re-renders only when a turn ends, such a date would go stale.
 *
 * IntlDateFormatter directly: no Symfony component formats dates, and Twig's format_datetime is a template filter (it
 * wraps the same ICU formatter).
 */
final readonly class NaturalDateExtension
{
    public function __construct(
        private ClockInterface $clock,
        private TranslatorInterface $translator,
    ) {
    }

    #[AsTwigFilter('natural_date')]
    public function format(\DateTimeInterface $at, string $timezone): string
    {
        $zone = new \DateTimeZone($timezone);
        $locale = $this->translator->getLocale();
        $local = \DateTimeImmutable::createFromInterface($at)->setTimezone($zone);
        $now = $this->clock->now()->setTimezone($zone);
        $daysAgo = $this->daysBetween($local, $now);

        return match (true) {
            // A date after now (clocks of two machines) counts as today.
            $daysAgo <= 0 => $this->translator->trans('date.today_at', ['time' => $this->time($local, $locale)]),
            1 === $daysAgo => $this->translator->trans('date.yesterday_at', ['time' => $this->time($local, $locale)]),
            $daysAgo < 7 => $this->pattern($local, $locale, 'EEEE'),
            $local->format('Y') === $now->format('Y') => $this->pattern($local, $locale, $this->bestPattern($locale, 'MMMMd')),
            default => (string) \IntlDateFormatter::create($locale, \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, $local->getTimezone())->format($local),
        };
    }

    /**
     * Calendar days from one date to the other, as written in their time zone: two midnights a DST change apart are 23
     * or 25 hours apart, still one day.
     */
    private function daysBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        $utc = new \DateTimeZone('UTC');
        $day = static fn (\DateTimeImmutable $date): \DateTimeImmutable => new \DateTimeImmutable($date->format('Y-m-d'), $utc);

        return (int) $day($from)->diff($day($to))->format('%r%a');
    }

    private function time(\DateTimeImmutable $date, string $locale): string
    {
        return (string) \IntlDateFormatter::create($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::SHORT, $date->getTimezone())->format($date);
    }

    private function pattern(\DateTimeImmutable $date, string $locale, string $pattern): string
    {
        return (string) \IntlDateFormatter::create($locale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $date->getTimezone(), null, $pattern)->format($date);
    }

    /**
     * The language's own order for a skeleton: "d MMMM" in French, "MMMM d" in English.
     */
    private function bestPattern(string $locale, string $skeleton): string
    {
        return (string) new \IntlDatePatternGenerator($locale)->getBestPattern($skeleton);
    }
}
