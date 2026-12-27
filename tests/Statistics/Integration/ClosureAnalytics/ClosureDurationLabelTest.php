<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\ClosureAnalytics;

use App\Statistics\ClosureAnalytics\Application\ClosureDurationLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

final class ClosureDurationLabelTest extends KernelTestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->reset();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function durations(): iterable
    {
        // 1 week (10,080) + 5 days (7,200) + 14 hours (840) + 7 minutes, which are left out from one day on.
        yield 'German weeks' => ['de', 18_127, "1\u{a0}Wo. 5\u{a0}Tg. 14\u{a0}Std."];
        yield 'German hours' => ['de', 477, "7\u{a0}Std. 57\u{a0}min"];
        yield 'English weeks' => ['en', 18_127, "1\u{a0}w 5\u{a0}d 14\u{a0}h"];
        yield 'English hours' => ['en', 477, "7\u{a0}h 57\u{a0}min"];
    }

    #[DataProvider('durations')]
    public function testUnitsFollowTheLanguageAndStayWithTheirNumber(string $locale, int $minutes, string $expected): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        self::assertSame($expected, self::getContainer()->get(ClosureDurationLabel::class)->format($minutes));
    }
}
