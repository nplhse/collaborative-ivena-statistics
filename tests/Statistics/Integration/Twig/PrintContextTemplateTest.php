<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/** Scope and period on a printed page (#1403). */
final class PrintContextTemplateTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    #[DataProvider('contexts')]
    public function testOnlyTheLast12MonthsGetTheirDates(string $locale, string $label, string $period, string $expected): void
    {
        self::mockTime('2026-03-31 10:00:00');
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        $html = self::getContainer()->get(Environment::class)->render('@Statistics/_print_context.html.twig', [
            'location' => 'Klinikum Nord',
            'periodLabel' => $label,
            'period' => $period,
        ]);

        self::assertSame($expected, trim(strip_tags($html)));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function contexts(): iterable
    {
        yield 'German, rolling period' => ['de', 'Letzte 12 Monate', 'last_12_months', 'Klinikum Nord · Letzte 12 Monate (1. Apr. 2025 – 31. März 2026)'];
        yield 'English, rolling period' => ['en', 'Last 12 months', 'last_12_months', 'Klinikum Nord · Last 12 months (Apr 1, 2025 – Mar 31, 2026)'];
        yield 'single month' => ['de', 'November 2025', 'month', 'Klinikum Nord · November 2025'];
        yield 'page without a period' => ['de', '', 'last_12_months', 'Klinikum Nord'];
    }
}
