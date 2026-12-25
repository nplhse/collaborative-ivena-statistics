<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Application\Statistics;

use App\Allocation\Domain\Entity\Hospital;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\FigureResult;
use App\Statistics\Contract\Widget\GroupedStatisticResult;
use App\Statistics\Contract\Widget\RankingResult;
use App\Statistics\Contract\Widget\StatisticResult;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Statistics\Contract\Widget\WidgetResultInterface;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitWidgets;
use Cois\Plugin\EdVisit\Domain\Entity\MtsAlias;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Infrastructure\Query\MtsCatalogQuery;
use Cois\Plugin\EdVisit\Infrastructure\Query\VisitDistributionQuery;
use Cois\Plugin\EdVisit\Infrastructure\Query\VisitDurationQuery;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\OverviewDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The results of the overview widgets (#2844) on the hand-made data of OverviewDataFixtures. 10–12 October 2026
 * holds 9 visits of the hospital (V1–V7, B2 at the first minute, B3 at the last) and 6 red EMS visits of the other one.
 */
#[ResetDatabase]
final class EdVisitWidgetsTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;
    use MatchingDataFixtures;
    use OverviewDataFixtures;

    private int $hospital;

    private int $otherHospital;

    /** @var array<string, int> */
    private array $visits;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $hospital = $this->encounterHospital();
        $otherHospital = $this->encounterHospital();
        $this->visits = $this->loadOverviewData($hospital, $otherHospital, $this->user());
        $this->hospital = $this->id($hospital);
        $this->otherHospital = $this->id($otherHospital);
    }

    public function testMtsCategoriesCountEveryVisitOfTheHospitalsInThePeriod(): void
    {
        $result = $this->distribution(EdVisitWidgets::MTS_CATEGORIES, [$this->hospital, $this->otherHospital]);

        self::assertEquals([
            'red' => ['cases' => 7, 'hospitalIds' => [$this->hospital, $this->otherHospital]],
            'orange' => ['cases' => 2, 'hospitalIds' => [$this->hospital]],
            'yellow' => ['cases' => 2, 'hospitalIds' => [$this->hospital]],
            'green' => ['cases' => 2, 'hospitalIds' => [$this->hospital]],
            'blue' => ['cases' => 1, 'hospitalIds' => [$this->hospital]],
            'not_documented' => ['cases' => 1, 'hospitalIds' => [$this->hospital]],
        ], $result->buckets, 'Red: V1 and the 6 visits of the other hospital; not documented: B2.');
        self::assertSame([$this->hospital => 9, $this->otherHospital => 6], $result->casesByHospital);
    }

    public function testArrivalModesCountADocumentedOtherModeApartFromAMissingOne(): void
    {
        self::assertEquals([
            'ambulance' => 3,
            'physician_vehicle' => 1,
            'patient_transport' => 1,
            'self' => 2,
            'other' => 1,
            'not_documented' => 1,
        ], $this->cases($this->distribution(EdVisitWidgets::ARRIVAL_MODES, [$this->hospital])), 'V1–V3; V4; B3; V5 and V6; V7; B2.');
    }

    public function testAnIndicatorCountsWithItsAliasAndHasTheNameOfTheCatalog(): void
    {
        $em = $this->encounterEntityManager();
        $em->persist(new MtsAlias(MtsCatalogKind::Indicator, 'schockzustand', 'Schockzustand', 'schock'));
        $em->flush();
        $em->getConnection()->update('encounter_mts_indicator', ['english_name' => 'Vomiting'], ['code' => 'erbrechen']);
        foreach (['V1' => 'schock', 'V2' => 'schock', 'V3' => 'schockzustand', 'V4' => 'erbrechen', 'V5' => '4711'] as $visit => $indicator) {
            $em->getConnection()->update('ed_visit', ['mts_indicator' => $indicator], ['encounter_id' => $this->visits[$visit]]);
        }

        $result = $this->widgetResult(EdVisitWidgets::TOP_MTS_INDICATORS, [$this->hospital]);

        self::assertInstanceOf(RankingResult::class, $result);
        self::assertEquals(['schock' => 3, 'erbrechen' => 1, '4711' => 1, 'not_documented' => 4], array_map(static fn (array $bucket): int => $bucket['cases'], $result->buckets), 'Not documented: V6, V7, B2 and B3.');
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $names = static fn (string $locale): array => array_map(static fn (TranslatableInterface $label): string => $label->trans($translator, $locale), $result->labels);
        self::assertEquals(['schock' => 'Schock', 'erbrechen' => 'Vomiting', '4711' => '4711'], $names('en'), 'German without an English name; a code without an entry stays a code.');
        self::assertEquals(['schock' => 'Schock', 'erbrechen' => 'Erbrechen', '4711' => '4711'], $names('de'));
    }

    public function testTheMeanTimeToPhysicianUsesThePlausibleDurationsOfAllHospitals(): void
    {
        $result = $this->widgetResult(EdVisitWidgets::MEAN_TIME_TO_PHYSICIAN, [$this->hospital]);
        self::assertInstanceOf(FigureResult::class, $result);
        self::assertEqualsWithDelta(57.0, $result->value, 0.001, '(20 + 40 + 60 + 120 + 45) / 5 of V1–V4 and V7; V5 is negative, the others have no time.');
        self::assertSame([$this->hospital => 5], $result->casesByHospital);

        $result = $this->widgetResult(EdVisitWidgets::MEAN_TIME_TO_PHYSICIAN, [$this->hospital, $this->otherHospital]);
        self::assertInstanceOf(FigureResult::class, $result);
        self::assertEqualsWithDelta(285 / 11, $result->value, 0.001, 'Every visit has the same weight: 6 more visits with 0 minutes.');
        self::assertSame([$this->hospital => 5, $this->otherHospital => 6], $result->casesByHospital);
    }

    public function testPhysicianToDischargePoolsTheHospitalsAndLeavesOutMoreThanADay(): void
    {
        $this->encounterEntityManager()->getConnection()->update('ed_visit', ['ed_discharge_at' => '2026-10-12 16:46'], ['encounter_id' => $this->visits['V7']]);

        $result = $this->widgetResult(EdVisitWidgets::PHYSICIAN_TO_DISCHARGE, [$this->hospital, $this->otherHospital]);

        self::assertEqualsWithDelta(new GroupedStatisticResult([
            'red' => new StatisticResult(0.0, 0.0, 0.0, [$this->hospital => 1, $this->otherHospital => 6], [10 => 0.0, 90 => 40.0]),
            'orange' => new StatisticResult(160.0, 150.0, 170.0, [$this->hospital => 2], [10 => 144.0, 90 => 176.0]),
            'yellow' => new StatisticResult(1440.0, 1440.0, 1440.0, [$this->hospital => 1], [10 => 1440.0, 90 => 1440.0]),
            'green' => new StatisticResult(10.0, 10.0, 10.0, [$this->hospital => 1], [10 => 10.0, 90 => 10.0]),
        ]), $result, 0.001, 'Red: V1 with 100 and six times 0; orange: V2 with 140 and V3 with 180; yellow: V4 with exactly one day; green: V5; blue: V7 with 1441 minutes is left out.');
    }

    public function testAPeriodWithoutVisitsHasNoResult(): void
    {
        $query = new WidgetQuery([$this->hospital], null, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2026-01-01'));
        foreach ([EdVisitWidgets::MTS_CATEGORIES, EdVisitWidgets::MEAN_TIME_TO_PHYSICIAN, EdVisitWidgets::PHYSICIAN_TO_DISCHARGE] as $widget) {
            self::assertNull($this->widgets()->result($widget, $query), $widget);
        }
    }

    /**
     * @param list<int> $hospitalIds
     */
    private function distribution(string $widget, array $hospitalIds): DistributionResult
    {
        $result = $this->widgetResult($widget, $hospitalIds);
        self::assertInstanceOf(DistributionResult::class, $result);

        return $result;
    }

    /**
     * @param list<int> $hospitalIds
     */
    private function widgetResult(string $widget, array $hospitalIds): ?WidgetResultInterface
    {
        return $this->widgets()->result($widget, new WidgetQuery($hospitalIds, null, new \DateTimeImmutable('2026-10-10'), new \DateTimeImmutable('2026-10-13')));
    }

    /**
     * @return array<string, int>
     */
    private function cases(DistributionResult $result): array
    {
        return array_map(static fn (array $bucket): int => $bucket['cases'], $result->buckets);
    }

    private function widgets(): EdVisitWidgets
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return new EdVisitWidgets(new VisitDistributionQuery($connection), new VisitDurationQuery($connection), new MtsCatalog(new MtsCatalogQuery($connection)));
    }

    private function id(Hospital $hospital): int
    {
        return $hospital->getId() ?? throw new \LogicException('The hospital is stored.');
    }
}
