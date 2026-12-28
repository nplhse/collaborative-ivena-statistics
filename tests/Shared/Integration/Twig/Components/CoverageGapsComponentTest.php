<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Twig\Components;

use App\Shared\Application\DataCoverage\CoverageGap;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\Test\InteractsWithTwigComponents;

final class CoverageGapsComponentTest extends KernelTestCase
{
    use InteractsWithTwigComponents;

    public function testTheEleventhGapIsCollapsedButCounted(): void
    {
        $gaps = array_map(
            static fn (int $day): CoverageGap => new CoverageGap(new \DateTimeImmutable('2026-01-'.$day), new \DateTimeImmutable('2026-01-'.($day + 1)), 2),
            range(1, 21, 2),
        );

        $crawler = new Crawler((string) $this->renderTwigComponent('CoverageGaps', ['gaps' => $gaps]));

        self::assertStringContainsString('11 gaps · 22 days', $crawler->filter('.badge')->text());
        self::assertCount(11, $crawler->filter('[data-testid="coverage-gap"]'));
        self::assertSame('21.01.2026 22.01.2026 2 days', $crawler->filter('details [data-testid="coverage-gap"]')->text());
    }

    public function testWithoutGapsOnlyTheGivenTextIsShown(): void
    {
        $crawler = new Crawler((string) $this->renderTwigComponent('CoverageGaps', ['gaps' => [], 'emptyText' => 'Nothing missing.']));

        self::assertSame('Nothing missing.', trim($crawler->text()));
    }
}
