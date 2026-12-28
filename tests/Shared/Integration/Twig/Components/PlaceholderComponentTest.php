<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class PlaceholderComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function shapes(): iterable
    {
        yield 'kpi' => [['shape' => 'kpi'], '.placeholder'];
        yield 'bar chart' => [['shape' => 'chart', 'chart' => 'bar'], '[data-placeholder-chart="bar"] .placeholder'];
        yield 'horizontal bar chart' => [['shape' => 'chart', 'chart' => 'bar-horizontal'], '[data-placeholder-chart="bar-horizontal"] .placeholder'];
        yield 'line chart' => [['shape' => 'chart', 'chart' => 'line'], '[data-placeholder-chart="line"] svg polyline'];
        yield 'heatmap' => [['shape' => 'chart', 'chart' => 'heatmap'], '[data-placeholder-chart="heatmap"] .placeholder'];
        yield 'table' => [['shape' => 'table'], 'table td .placeholder'];
        yield 'list' => [['shape' => 'list'], '.d-flex .placeholder'];
        yield 'map' => [['shape' => 'map'], '.chart-lg.bg-secondary-lt'];
    }

    /** @param array<string, mixed> $props */
    #[DataProvider('shapes')]
    public function testEachShapeIsHiddenAndHasNoText(array $props, string $selector): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('Placeholder', $props));

        $root = $crawler->filter('.withheld-placeholder');
        self::assertSame(
            ['true', '', 1],
            [$root->attr('aria-hidden'), trim($root->text('')), $crawler->filter($selector)->count() > 0 ? 1 : 0],
        );
    }

    public function testTableHasTheRequestedRowsAndColumns(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('Placeholder', ['shape' => 'table', 'rows' => 3, 'columns' => 2]));

        self::assertSame([3, 6], [$crawler->filter('tr')->count(), $crawler->filter('td')->count()]);
    }
}
