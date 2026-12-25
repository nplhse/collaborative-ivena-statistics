<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class CoverageLegendComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testNamesTheGivenStatesAndTheOwnNameOfNoRecords(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('CoverageLegend', ['states' => ['no-records', 'gap'], 'noRecordsLabel' => 'No allocations']));

        self::assertSame(['No allocations', 'Possible gap'], $crawler->filter('.coverage-legend-item')->each(static fn (Crawler $item): string => $item->text()));
        self::assertCount(0, $crawler->filter('.coverage-legend-scale'));
    }
}
