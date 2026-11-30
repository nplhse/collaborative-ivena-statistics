<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Twig;

use App\Statistics\Application\DTO\StatisticWidget;
use App\Statistics\Application\DTO\StatisticWidgetType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

final class HospitalSummaryDeckTemplateTest extends KernelTestCase
{
    /**
     * #1786: the allocation tile shows the count only; the share line ("100 % of N") was always 100 %.
     */
    public function testAllocationTileShowsTheCountWithoutAShareLine(): void
    {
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
            ['1.234', 0],
            [trim($tile->filter('.h1')->text()), $tile->filter('.text-secondary')->count()],
        );
    }
}
