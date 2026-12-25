<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Widget\StatisticsWidgetRegistry;
use App\Statistics\Contract\StatisticsPolicy;
use App\Statistics\Contract\Widget\StatisticsWidget;
use App\Statistics\Contract\Widget\StatisticsWidgetProviderInterface;
use App\Statistics\Contract\Widget\WidgetForm;
use App\Statistics\Contract\Widget\WidgetQuery;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The widgets of the test plugin on the overview (#2844): a KPI for the own hospitals and a shared statistics card.
 *
 * The viewer owns hospital A (stays of 2 and 4 days) and hospital B (one stay of 9 days); each has one allocation. All
 * data is of June 2025. The mean of the three stays is 5 days.
 */
final class OverviewWidgetsControllerTest extends DashboardControllerTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;

    private const string QUERY = 'scope=my_hospitals&period=month&year=2025&month=6';

    private const string PAGE_FRAME = '[data-testid="stats-overview-widgets-inpatient_stay-frame"]';

    private const string KPI = '[data-testid="stats-widget-inpatient_stay.mean_length_of_stay"]';

    private const string AGE = '[data-testid="stats-widget-inpatient_stay.age"]';

    public function testThePageEmbedsAFrameWithTheWidgetsOfThePlugin(): void
    {
        $client = self::createClient();
        [$viewer, $hospitalA, $hospitalB] = $this->arrange();
        $this->encounterGrant($hospitalA, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $this->encounterGrant($hospitalB, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $client->loginUser($viewer);

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?'.self::QUERY);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::KPI);

        $client->request(Request::METHOD_GET, (string) $crawler->filter(self::PAGE_FRAME)->attr('src'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#stats-overview-widgets-inpatient_stay h2', 'Inpatient stays (test)');
        self::assertSelectorTextSame(self::KPI.' .h1', '5 days');
        self::assertSelectorTextContains(self::AGE, 'n = 2 from 2 of 2 hospitals');
        self::assertSelectorTextContains('[data-testid="inpatient-stay-test-widget-age"]', '50 years');
    }

    public function testOneHospitalWithoutTheGrantRemovesTheWidgetForTheWholeScope(): void
    {
        $client = self::createClient();
        [$viewer, $hospitalA, $hospitalB] = $this->arrange();
        $this->encounterGrant($hospitalA, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $this->encounterGrant($hospitalB, $viewer, [EncounterGrantAction::ViewCases], 'ed_visit');
        $client->loginUser($viewer);

        $client->request(Request::METHOD_GET, '/statistics/overview/widgets/inpatient_stay?'.self::QUERY);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::KPI);
        self::assertSelectorExists(self::AGE);
    }

    public function testWithoutAnAllowedWidgetThePageHasNoFrameAndTheRequestIsRefused(): void
    {
        $client = self::createClient();
        [$viewer] = $this->arrange();
        $client->loginUser($viewer);
        $client->disableReboot();
        self::getContainer()->set(StatisticsWidgetRegistry::class, new StatisticsWidgetRegistry([$this->ownHospitalsProvider()]));

        $client->request(Request::METHOD_GET, '/statistics/?'.self::QUERY);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="stats-charts"]');
        self::assertSelectorNotExists(self::PAGE_FRAME);

        $client->request(Request::METHOD_GET, '/statistics/overview/widgets/inpatient_stay?'.self::QUERY);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * The widgets do not know the drawer; next to filtered figures they would show another population.
     */
    public function testAnActiveFilterDrawerLeavesTheWidgetsOut(): void
    {
        $client = self::createClient();
        [$viewer] = $this->arrange();
        $client->loginUser($viewer);

        $client->request(Request::METHOD_GET, '/statistics/?'.self::QUERY.'&gender=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::PAGE_FRAME);

        $client->request(Request::METHOD_GET, '/statistics/overview/widgets/inpatient_stay?'.self::QUERY.'&gender=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists(self::AGE);
    }

    /**
     * @return array{User, Hospital, Hospital}
     */
    private function arrange(): array
    {
        $viewer = $this->user();
        $hospitalA = $this->hospital($viewer);
        $hospitalB = $this->hospital($viewer);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        InfectionFactory::createOne();
        IndicationRawFactory::createOne();
        IndicationNormalizedFactory::createOne();

        $imports = [];
        foreach ([[$hospitalA, 40, [2, 4]], [$hospitalB, 60, [9]]] as [$hospital, $age, $stays]) {
            $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $viewer]);
            $imports[] = (int) $import->getId();
            AllocationFactory::createOne([
                'createdAt' => new \DateTimeImmutable('2025-06-10 10:00'),
                'arrivalAt' => new \DateTimeImmutable('2025-06-10 10:30'),
                'age' => $age,
                'gender' => AllocationGender::MALE,
                'import' => $import,
                'hospital' => $hospital,
                'state' => $hospital->getState(),
                'dispatchArea' => $hospital->getDispatchArea(),
            ]);
            $this->stays($hospital, $stays);
        }
        self::rebuildProjectionForImports($imports);
        self::refreshOverviewMaterializedViews();

        return [$viewer, $hospitalA, $hospitalB];
    }

    /**
     * @param list<int> $days length of each stay
     */
    private function stays(Hospital $hospital, array $days): void
    {
        $import = (int) $this->encounterImport($hospital, 'stays')->getId();
        foreach ($days as $length) {
            $this->entityManager()->getConnection()->insert('test_inpatient_stay', [
                'hospital_id' => $hospital->getId(),
                'key_generation' => 1,
                'import_id' => $import,
                'stay_fingerprint' => hash('sha256', 'stay '.$length),
                'case_key' => hash('sha256', 'case '.$length),
                'admitted_at' => '2025-06-10 08:00',
                'discharged_at' => new \DateTimeImmutable('2025-06-10 08:00')->modify(\sprintf('+%d days', $length))->format('Y-m-d H:i'),
            ]);
        }
    }

    private function ownHospitalsProvider(): StatisticsWidgetProviderInterface
    {
        return new class implements StatisticsWidgetProviderInterface {
            #[\Override]
            public static function pluginKey(): string
            {
                return 'inpatient_stay';
            }

            #[\Override]
            public static function widgets(): array
            {
                return [new StatisticsWidget('inpatient_stay.own', new TranslatableMessage('Own'), WidgetForm::Figure, StatisticsPolicy::OwnHospitals)];
            }

            #[\Override]
            public function result(string $widgetKey, WidgetQuery $query): never
            {
                throw new \LogicException('A refused widget is never calculated.');
            }
        };
    }
}
