<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\UI;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The shared agreement and points of a pair (`@EdVisit/review/_score.html.twig`, #1402).
 */
final class ScoreTemplateTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{?float, ?int, string}>
     */
    public static function values(): iterable
    {
        yield 'several points' => [0.8889, 7, '0.89 · +7 points'];
        yield 'one point' => [0.5, 1, '0.50 · +1 point'];
        yield 'negative points' => [0.06, -2, '0.06 · -2 points'];
        yield 'zero points' => [0.25, 0, '0.25 · +0 points'];
        yield 'no agreement' => [null, 3, '– · +3 points'];
        yield 'no points' => [0.97, null, '0.97'];
    }

    #[DataProvider('values')]
    public function testTheInlineScoreShowsAgreementThenPoints(?float $agreement, ?int $points, string $text): void
    {
        $crawler = $this->render(['agreement' => $agreement, 'points' => $points, 'test_id' => 'score']);

        self::assertSame($text, trim(preg_replace('/\s+/', ' ', $crawler->filter('[data-test="score"]')->text()) ?? ''));
        self::assertSame(null === $points ? '' : (string) $points, $crawler->filter('[data-test="score"]')->attr('data-points'));
    }

    public function testTheLargeScoreIsTheHeadlineOfTheComparison(): void
    {
        $crawler = $this->render(['agreement' => 0.8889, 'points' => 7, 'size' => 'lg', 'test_id' => 'headline']);

        self::assertSame('0.89', trim($crawler->filter('.h2[data-test="headline"]')->text()));
        self::assertSame(['Agreement', '+7 points'], $crawler->filter('.text-secondary.small')->each(static fn (Crawler $line): string => trim($line->text())));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function render(array $context): Crawler
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        return new Crawler('<div>'.$twig->render('@EdVisit/review/_score.html.twig', $context).'</div>');
    }
}
