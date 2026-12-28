<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\SummarizedReport\Monthly\Dto\MonthlyReportSegment;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

/**
 * The legend of the monthly report shows count, share and the change of the share in the reader's locale (#2003).
 */
final class DistributionLegendTemplateTest extends KernelTestCase
{
    protected function tearDown(): void
    {
        if (self::$booted) {
            self::getContainer()->get(LocaleSwitcher::class)->reset();
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        // 1234 cases, 12.25% rounds half up to 12.3, +2.45 pp to +2.5.
        yield 'English' => ['en', '1,234 (12.3%, +2.5 pp)'];
        yield 'German' => ['de', '1.234 (12,3 %, +2,5 %-Punkte)']; // the crawler turns the non-breaking space into a space
    }

    #[DataProvider('locales')]
    public function testCountShareAndChangeFollowTheReadersLocale(string $locale, string $expected): void
    {
        self::bootKernel();
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $html = $twig->render('@Statistics/reports/types/_distribution_legend.html.twig', [
            'segments' => [new MonthlyReportSegment('Female', 1234, 12.25, 'bg-primary', 2.45)],
        ]);

        // Only the visible text; DeltaBadgeTest covers the text for screen readers.
        $html = (string) preg_replace('~<span class="visually-hidden">.*?</span>~s', '', $html);
        $text = trim((string) preg_replace('/\s+/u', ' ', new Crawler($html)->filter('.text-secondary')->text()));
        self::assertSame($expected, str_replace([' ,', '( ', ' )'], [',', '(', ')'], $text));
    }
}
