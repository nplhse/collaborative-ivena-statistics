<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Translation\LocaleSwitcher;
use Twig\Environment;

final class HospitalSummaryDeckTemplateTest extends KernelTestCase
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
        // #2003: the thousands separator follows the reader.
        yield 'English' => ['en', '1,234'];
        yield 'German' => ['de', '1.234'];
    }

    /**
     * #1786: the allocation tile shows the count only; the share line ("100 % of N") was always 100 %.
     */
    #[DataProvider('locales')]
    public function testAllocationTileShowsTheCountWithoutAShareLine(string $locale, string $expectedCount): void
    {
        self::bootKernel();
        self::getContainer()->get(LocaleSwitcher::class)->setLocale($locale);

        $segment = ['labelTranslationKey' => 'Female', 'barClass' => 'bg-primary', 'count' => 1234, 'percent' => 100];
        $widget = new StatisticWidget(StatisticWidgetType::SummaryDeck, 'summary', [
            'kpi' => ['subheaderTranslationKey' => 'Allocations', 'value' => 1234],
            'gender' => ['titleTranslationKey' => 'Gender', 'segments' => [$segment], 'actions' => []],
            'urgency' => ['titleTranslationKey' => 'Urgency', 'segments' => [$segment], 'actions' => []],
        ]);

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $tile = new Crawler($twig->render('@Statistics/dashboard/_hospital_summary_deck.html.twig', ['widget' => $widget]))
            ->filter('.card-body')->first();

        self::assertSame(
            [$expectedCount, 0],
            [trim($tile->filter('.h1')->text()), $tile->filter('.text-secondary')->count()],
        );
    }

    /**
     * #3133: the name does not fit next to the figures, so the card shows the code and the name is the tooltip.
     */
    public function testUrgencyLegendShowsTheCodeWithTheNameAsTooltip(): void
    {
        self::bootKernel();
        self::getContainer()->get(LocaleSwitcher::class)->setLocale('de');

        $segment = ['labelTranslationKey' => 'label.urgency.emergency', 'barClass' => 'bg-urgency-1', 'count' => 365, 'percent' => 33.4];
        $widget = new StatisticWidget(StatisticWidgetType::SummaryDeck, 'summary', [
            'kpi' => ['subheaderTranslationKey' => 'Allocations', 'value' => 365],
            'gender' => ['titleTranslationKey' => 'Gender', 'segments' => [], 'actions' => []],
            'urgency' => ['titleTranslationKey' => 'Urgency', 'segments' => [$segment], 'actions' => []],
        ]);

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(Environment::class, $twig);
        $card = new Crawler($twig->render('@Statistics/dashboard/_hospital_summary_deck.html.twig', ['widget' => $widget]))
            ->filter('.card-body')->last();

        self::assertSame('SK1', $card->filter('[title="SK1 (Notfallversorgung)"] [aria-hidden]')->text());
    }
}
