<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Twig\NaturalDateExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The conversation list's dates: as one would say them, in the account's time zone and the
 * page's language.
 */
final class NaturalDateExtensionTest extends KernelTestCase
{
    private const string PARIS = 'Europe/Paris';

    public function testADateIsSaidAsOneWouldSayItInEnglish(): void
    {
        // Tuesday 8 December 2026, 15:00 in Paris.
        $dates = $this->extension('2026-12-08 14:00:00');

        $said = $this->in('en', static fn (): array => [
            $dates->format(new \DateTimeImmutable('2026-12-08 13:12:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-12-07 17:05:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-12-03 09:00:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-11-28 09:00:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2025-11-28 09:00:00 UTC'), self::PARIS),
        ]);

        self::assertMatchesRegularExpression('/^today at 2:12\h?PM$/u', $said[0]);
        self::assertMatchesRegularExpression('/^yesterday at 6:05\h?PM$/u', $said[1]);
        self::assertSame(['Thursday', 'November 28', 'November 28, 2025'], \array_slice($said, 2));
    }

    public function testInFrenchTheDayComesFirst(): void
    {
        $dates = $this->extension('2026-12-08 14:00:00');

        self::assertSame(['aujourd’hui à 14:12', 'hier à 18:05', 'jeudi', '28 novembre', '28 novembre 2025'], $this->in('fr', static fn (): array => [
            $dates->format(new \DateTimeImmutable('2026-12-08 13:12:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-12-07 17:05:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-12-03 09:00:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-11-28 09:00:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2025-11-28 09:00:00 UTC'), self::PARIS),
        ]));
    }

    public function testTheDayIsTheAccountsNotUtcs(): void
    {
        $dates = $this->extension('2026-12-08 14:00:00');

        // 23:30 UTC on the 7th is 00:30 on the 8th in Paris: today there, yesterday in UTC.
        self::assertSame(['aujourd’hui à 00:30', 'hier à 23:30'], $this->in('fr', static fn (): array => [
            $dates->format(new \DateTimeImmutable('2026-12-07 23:30:00 UTC'), self::PARIS),
            $dates->format(new \DateTimeImmutable('2026-12-07 23:30:00 UTC'), 'UTC'),
        ]));
    }

    public function testADaylightSavingChangeIsStillOneDay(): void
    {
        // Monday 30 March 2026, the day after Paris moved to summer time: Sunday's midnight is 23 hours before.
        $dates = $this->extension('2026-03-30 08:00:00');

        self::assertSame('hier à 00:30', $this->in('fr', static fn (): string => $dates->format(new \DateTimeImmutable('2026-03-28 23:30:00 UTC'), self::PARIS)));
    }

    private function extension(string $nowUtc): NaturalDateExtension
    {
        return new NaturalDateExtension(new MockClock($nowUtc, 'UTC'), self::getContainer()->get(TranslatorInterface::class));
    }

    /**
     * @template T
     *
     * @param callable(): T $said
     *
     * @return T
     */
    private function in(string $locale, callable $said): mixed
    {
        return self::getContainer()->get(LocaleSwitcher::class)->runWithLocale($locale, $said);
    }
}
