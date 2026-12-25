<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Application\Statistics;

use App\Allocation\Domain\Entity\Hospital;
use App\Statistics\Contract\Widget\DistributionResult;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitWidgets;
use Cois\Plugin\EdVisit\Domain\Entity\MtsAlias;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Cois\Plugin\EdVisit\Infrastructure\Query\VisitDistributionQuery;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Cois\Plugin\EdVisit\Tests\Support\OverviewDataFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The distributions of the overview widgets (#2844) on the hand-made data of OverviewDataFixtures. 10–12 October 2026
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

    public function testAnIndicatorCountsWithItsAliasAndAnUnknownOneAsUnlisted(): void
    {
        $em = $this->encounterEntityManager();
        $em->persist(new MtsAlias(MtsCatalogKind::Indicator, 'schockzustand', 'Schockzustand', 'schock'));
        $em->flush();
        foreach (['V1' => 'schock', 'V2' => 'schock', 'V3' => 'schockzustand', 'V4' => 'erbrechen', 'V5' => 'neu_a', 'V6' => 'neu_b'] as $visit => $indicator) {
            $em->getConnection()->update('ed_visit', ['mts_indicator' => $indicator], ['encounter_id' => $this->visits[$visit]]);
        }

        self::assertEquals(
            ['schock' => 3, 'erbrechen' => 1, 'unlisted' => 2, 'not_documented' => 3],
            $this->cases($this->distribution(EdVisitWidgets::TOP_MTS_INDICATORS, [$this->hospital])),
            'Not documented: V7, B2 and B3.',
        );
    }

    public function testAPeriodWithoutVisitsHasNoResult(): void
    {
        self::assertNull($this->widgets()->result(EdVisitWidgets::MTS_CATEGORIES, new WidgetQuery([$this->hospital], null, new \DateTimeImmutable('2025-01-01'), new \DateTimeImmutable('2026-01-01'))));
    }

    /**
     * @param list<int> $hospitalIds
     */
    private function distribution(string $widget, array $hospitalIds): DistributionResult
    {
        $result = $this->widgets()->result($widget, new WidgetQuery($hospitalIds, null, new \DateTimeImmutable('2026-10-10'), new \DateTimeImmutable('2026-10-13')));
        self::assertInstanceOf(DistributionResult::class, $result);

        return $result;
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

        return new EdVisitWidgets(new VisitDistributionQuery($connection));
    }

    private function id(Hospital $hospital): int
    {
        return $hospital->getId() ?? throw new \LogicException('The hospital is stored.');
    }
}
