<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/** The note below a chart with hidden values (#3311). */
final class HiddenValuesLegendTemplateTest extends KernelTestCase
{
    /** @param array<string, mixed> $spec */
    #[DataProvider('charts')]
    public function testTheNoteFitsTheWayTheChartShowsAHiddenValue(array $spec, string $expected): void
    {
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('de');

        $html = self::getContainer()->get(Environment::class)->render('@Statistics/_hidden_values_legend.html.twig', ['spec' => $spec]);

        self::assertSame($expected, trim(strip_tags($html)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function charts(): iterable
    {
        $line = 'Lücke: Wert verborgen oder nicht vorhanden';
        $bar = 'Grauer Strich: Wert verborgen';
        $stacked = 'Einige Werte sind verborgen. Balken können deshalb zu niedrig sein.';
        $series = ['series' => [['suppressedLabels' => [null, null]], ['suppressedLabels' => [null, '< 10']]]];

        yield 'bars' => [['chartType' => 'bar', 'suppressedLabels' => [null, '< 10']], $bar];
        yield 'grouped bars' => [['chartType' => 'bar', 'barGrouped' => true, 'percentScale' => false] + $series, $bar];
        yield 'shares within each group' => [['chartType' => 'bar', 'barGrouped' => true, 'percentScale' => true, 'seriesShare' => true] + $series, $bar];
        yield 'stacked bars' => [['chartType' => 'bar', 'stacked' => true, 'percentScale' => false] + $series, $stacked];
        yield 'grouped shares, drawn stacked' => [['chartType' => 'bar', 'barGrouped' => true, 'percentScale' => true] + $series, $stacked];
        yield 'line' => [['chartType' => 'line'] + $series, $line];
        yield 'nothing hidden' => [['chartType' => 'bar', 'suppressedLabels' => [null, null]], ''];
        yield 'heatmap, has its own legend' => [['chartType' => 'heatmap', 'suppressedLabels' => [[null, '< 10']]], ''];
    }
}
