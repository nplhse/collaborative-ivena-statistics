<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\ExplorerDescriptionFactory;
use App\Statistics\AnalysisExplorer\Domain\DTO\AnalysisAxisRef;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionGrain;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\LocaleAwareInterface;

/**
 * The generated description with the real texts: it names the shown metric (#3100), and each period reads correctly.
 */
final class ExplorerGeneratedDescriptionTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, string, AnalysisMetricKey, AnalysisAxisRef, ?AnalysisAxisRef}>
     */
    public static function descriptions(): iterable
    {
        $count = AnalysisMetricKey::AllocationCount;
        $rate = AnalysisMetricKey::ResusRate;
        $urgency = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Urgency->value);
        $gender = AnalysisAxisRef::breakdown(AnalysisDimensionKey::Gender->value);
        $month = AnalysisAxisRef::time(AnalysisDimensionGrain::Month);

        yield 'DE rate over time' => ['de', 'Schockraumrate im Jahresverlauf, saisonal (monatlich).', $rate, $month, null];
        yield 'DE rate by dimension over time' => ['de', 'Schockraumrate nach Dringlichkeit, saisonal (monatlich), dargestellt als Balkendiagramm.', $rate, $month, $urgency];
        yield 'DE rate by dimension, months as columns' => ['de', 'Schockraumrate nach Dringlichkeit, saisonal (monatlich).', $rate, $urgency, $month];
        yield 'DE rate cross table' => ['de', 'Schockraumrate gruppiert nach Dringlichkeit.', $rate, $urgency, $gender];
        yield 'EN rate over time' => ['en', 'Resuscitation room rate within the year, seasonally (monthly).', $rate, $month, null];

        yield 'DE counts by quarter' => ['de', 'Saisonale vierteljährliche Zuweisungszahlen.', $count, AnalysisAxisRef::time(AnalysisDimensionGrain::Quarter), null];
        yield 'DE counts by week' => ['de', 'Saisonale wöchentliche Zuweisungszahlen.', $count, AnalysisAxisRef::time(AnalysisDimensionGrain::Week), null];
        yield 'DE counts of the whole period' => ['de', 'Gesamte Zuweisungszahlen.', $count, AnalysisAxisRef::time(AnalysisDimensionGrain::Total), null];
        yield 'EN counts by quarter' => ['en', 'Seasonal quarterly allocation totals.', $count, AnalysisAxisRef::time(AnalysisDimensionGrain::Quarter), null];
        yield 'EN counts by week' => ['en', 'Seasonal weekly allocation totals.', $count, AnalysisAxisRef::time(AnalysisDimensionGrain::Week), null];
        yield 'DE counts, whole period as column' => ['de', 'Zuweisungszahlen nach Dringlichkeit, gruppiert nach Gesamt (gesamter Zeitraum).', $count, $urgency, AnalysisAxisRef::time(AnalysisDimensionGrain::Total)];
        yield 'DE counts, months as columns' => ['de', 'Zuweisungszahlen nach Dringlichkeit, gruppiert nach Monat (saisonal).', $count, $urgency, $month];
    }

    #[DataProvider('descriptions')]
    public function testGeneratedDescription(string $locale, string $expected, AnalysisMetricKey $metricKey, AnalysisAxisRef $rowAxis, ?AnalysisAxisRef $columnAxis): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get('translator');
        self::assertInstanceOf(LocaleAwareInterface::class, $translator);
        $translator->setLocale($locale);

        self::assertSame($expected, self::getContainer()->get(ExplorerDescriptionFactory::class)->descriptionForAxes(
            $rowAxis,
            $columnAxis,
            ChartPresentationType::Bar,
            AnalysisDataSourceKey::Allocations,
            $metricKey,
        ));
    }
}
