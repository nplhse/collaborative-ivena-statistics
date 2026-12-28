<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class DeltaBadgeTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testPositivePercentRendersBadgeWithSignAndAccessibleName(): void
    {
        $html = $this->render([
            'value' => 1.2,
            'unit' => 'percent',
            'colorizeTrend' => true,
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
            'data-testid' => 'delta',
        ]);

        self::assertStringContainsString('badge bg-green-lt stats-rank-shift-badge', $html);
        self::assertStringContainsString('+1.2%', $html);
        self::assertStringContainsString('<span class="visually-hidden">+1.2% versus comparison A</span>', $html);
        self::assertStringContainsString('data-testid="delta"', $html);
        self::assertStringNotContainsString('pp', $html);
    }

    public function testNegativeCountRendersTextWithoutBadge(): void
    {
        $html = $this->render([
            'value' => -3,
            'unit' => 'count',
            'display' => 'text',
            'colorizeTrend' => true,
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertStringContainsString('class="text-red text-nowrap position-relative"', $html);
        self::assertMatchesRegularExpression('/-3\s*</', $html);
        self::assertStringNotContainsString('badge', $html);
    }

    public function testNegativePercentBadgeKeepsExtraClassAndTitle(): void
    {
        $html = $this->render([
            'value' => -4.5,
            'unit' => 'percent',
            'colorizeTrend' => true,
            'ariaKey' => 'stats.reports.transport_time_profile.delta.aria',
            'extraClass' => 'stats-ttp-marker',
            'title' => 'Regular: 8,0 %',
        ]);

        self::assertStringContainsString('badge bg-red-lt stats-rank-shift-badge stats-ttp-marker', $html);
        self::assertStringContainsString('title="Regular: 8,0 %"', $html);
        self::assertStringContainsString('-4.5%', $html);
        self::assertStringContainsString('<span class="visually-hidden">-4.5% versus the overall population</span>', $html);
    }

    public function testZeroNeutralTextOmitsDirectionalColour(): void
    {
        $html = $this->render([
            'value' => 0,
            'unit' => 'percent',
            'display' => 'text',
            'whenZero' => 'neutral',
            'colorizeTrend' => true,
            'ariaKey' => 'stats.case_flow.segment.delta.aria',
        ]);

        self::assertStringContainsString('class="text-secondary text-nowrap position-relative"', $html);
        self::assertStringContainsString('0.0%', $html);
        self::assertStringNotContainsString('text-green', $html);
        self::assertStringNotContainsString('text-red', $html);
        self::assertStringNotContainsString('badge', $html);
    }

    /**
     * @return iterable<string, array{float, bool, bool, string}>
     */
    public static function trendColours(): iterable
    {
        yield 'increase, not coloured (default)' => [2.0, false, false, 'badge bg-secondary-lt'];
        yield 'decrease, not coloured (default)' => [-2.0, false, false, 'badge bg-secondary-lt'];
        yield 'increase, coloured' => [2.0, true, false, 'badge bg-green-lt'];
        yield 'decrease, coloured' => [-2.0, true, false, 'badge bg-red-lt'];
        yield 'increase, coloured and inverted' => [2.0, true, true, 'badge bg-red-lt'];
        yield 'decrease, coloured and inverted' => [-2.0, true, true, 'badge bg-green-lt'];
        // invertTrend alone has no effect: without colorizeTrend the change stays neutral.
        yield 'increase, inverted only' => [2.0, false, true, 'badge bg-secondary-lt'];
        yield 'decrease, inverted only' => [-2.0, false, true, 'badge bg-secondary-lt'];
    }

    #[DataProvider('trendColours')]
    public function testColourFollowsColorizeAndInvertTrend(float $value, bool $colorize, bool $invert, string $expectedClass): void
    {
        $html = $this->render([
            'value' => $value,
            'unit' => 'count',
            'colorizeTrend' => $colorize,
            'invertTrend' => $invert,
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertStringContainsString($expectedClass.' stats-rank-shift-badge', $html);
        // The sign carries the direction without colour.
        self::assertMatchesRegularExpression($value > 0 ? '/>\+2\s*</' : '/>-2\s*</', $html);
    }

    public function testMinutesUseMinuteSuffix(): void
    {
        $html = $this->render([
            'value' => 1.2,
            'unit' => 'minutes',
            'display' => 'text',
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertStringContainsString('+1.2 min', $html);
    }

    public function testDecimalUnitUsesOneDecimalPlaceWithoutSuffix(): void
    {
        $html = $this->render([
            'value' => 1.25,
            'unit' => 'decimal',
            'display' => 'text',
            'whenZero' => 'neutral',
            'ariaKey' => 'stats.closure.volume.deviation.absolute.aria',
        ]);

        self::assertStringContainsString('+1.3', $html);
        self::assertStringNotContainsString('%', $html);
    }

    public function testZeroIsHiddenByDefault(): void
    {
        $html = $this->render([
            'value' => 0,
            'unit' => 'percent',
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertSame('', trim($html));
    }

    public function testZeroNeutralOmitsSignAndDirectionalColour(): void
    {
        $html = $this->render([
            'value' => 0.0,
            'unit' => 'percent',
            'whenZero' => 'neutral',
            'colorizeTrend' => true,
            'invertTrend' => true,
            'ariaKey' => 'stats.case_flow.segment.delta.aria',
        ]);

        self::assertStringContainsString('bg-secondary-lt', $html);
        self::assertMatchesRegularExpression('/0.0%\s*</', $html);
        self::assertStringNotContainsString('+0.0%', $html);
        self::assertStringNotContainsString('bg-green-lt', $html);
        self::assertStringNotContainsString('bg-red-lt', $html);
    }

    public function testNullRendersNothing(): void
    {
        $html = $this->render([
            'value' => null,
            'unit' => 'percent',
            'whenZero' => 'neutral',
            'ariaKey' => 'stats.case_flow.segment.delta.aria',
        ]);

        self::assertSame('', trim($html));
    }

    public function testPercentagePointsUseSpelledOutUnitForTitleAndAccessibleName(): void
    {
        // Share 25.0% vs. 20.0%: +5.0 percentage points.
        $html = $this->render([
            'value' => 5.0,
            'unit' => 'pp',
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertMatchesRegularExpression('/>\+5.0 pp\s*</', $html);
        self::assertStringContainsString('title="percentage points (difference between two shares)"', $html);
        self::assertStringContainsString('<span class="visually-hidden">+5.0 percentage points versus comparison A</span>', $html);
        self::assertStringNotContainsString('%', $html);
    }

    public function testTheUnitCanBeLeftOutInPrint(): void
    {
        $html = $this->render([
            'value' => 13.4,
            'unit' => 'pp',
            'unitInPrint' => false,
            'ariaKey' => 'stats.top_lists.comparison.delta.aria',
        ]);

        self::assertStringContainsString('<span class="d-print-none" aria-hidden="true">+13.4 pp</span>', $html);
        self::assertStringContainsString('<span class="d-none d-print-inline" aria-hidden="true">+13.4</span>', $html);
    }

    public function testPercentagePointsKeepExplicitTitleAndUseGermanUnit(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(LocaleAwareInterface::class, $translator);
        $translator->setLocale('de');

        $html = (string) $this->renderTwigComponent('Statistics:DeltaIndicator', [
            'value' => -2.5,
            'unit' => 'pp',
            'display' => 'text',
            'ariaKey' => 'stats.case_flow.segment.delta.aria',
            'title' => 'Regulär: 8,0 %',
        ]);

        self::assertMatchesRegularExpression('/>-2,5 %-Punkte\s*</', $html);
        self::assertStringContainsString('text-nowrap', $html, 'the unit must not wrap at its hyphen (#1608)');
        self::assertStringContainsString('title="Regulär: 8,0 %"', $html);
        self::assertStringContainsString('<span class="visually-hidden">-2,5 Prozentpunkte gegenüber der Grundgesamtheit</span>', $html);
    }

    /**
     * Same digits and rounding (half up) in both languages, only the separators follow the reader (#2003).
     *
     * @return iterable<string, array{float, string, string, string}>
     */
    public static function separatorsByLocale(): iterable
    {
        yield 'percent with thousands' => [1234.5, 'percent', "+1.234,5\u{00A0}%", '+1,234.5%'];
        yield 'count with thousands' => [-1234.0, 'count', '-1.234', '-1,234'];
        yield 'minutes, 1.25 rounds half up' => [1.25, 'minutes', '+1,3 min', '+1.3 min'];
        yield 'decimal, -2.45 rounds half up' => [-2.45, 'decimal', '-2,5', '-2.5'];
        yield 'percentage points' => [2.5, 'pp', '+2,5 %-Punkte', '+2.5 pp'];
    }

    #[DataProvider('separatorsByLocale')]
    public function testSeparatorsFollowTheReadersLocale(float $value, string $unit, string $german, string $english): void
    {
        $props = ['value' => $value, 'unit' => $unit, 'display' => 'text', 'ariaKey' => 'stats.top_lists.comparison.delta.aria'];

        self::assertMatchesRegularExpression('/>'.preg_quote($english, '/').'\s*</', $this->render($props));
        self::assertMatchesRegularExpression('/>'.preg_quote($german, '/').'\s*</', $this->render($props, 'de'));
    }

    /**
     * @param array<string, mixed> $props
     */
    private function render(array $props, ?string $locale = null): string
    {
        self::bootKernel();
        if (null !== $locale) {
            $translator = self::getContainer()->get('translator');
            self::assertInstanceOf(LocaleAwareInterface::class, $translator);
            $translator->setLocale($locale);
        }

        return (string) $this->renderTwigComponent('Statistics:DeltaIndicator', $props);
    }
}
