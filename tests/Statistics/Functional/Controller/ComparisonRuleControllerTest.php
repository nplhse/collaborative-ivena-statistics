<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\Controller;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * A cross-hospital result with a single contributing hospital fails the comparison rule (#1857): a participant sees
 * the placeholder state, an administrator the figures.
 */
final class ComparisonRuleControllerTest extends DashboardControllerTestCase
{
    use ClockSensitiveTrait;

    /** @return iterable<string, array{string, string}> */
    public static function pages(): iterable
    {
        yield 'dashboard' => ['/statistics/?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
        yield 'self benchmark frame' => ['/statistics/overview/self-benchmark?scope=public&period=all', '[data-testid="stats-overview-self-benchmark-withheld"]'];
        yield 'top reports frame' => ['/statistics/overview/top-reports?scope=public&period=all', '[data-testid="stats-overview-top-reports-withheld"]'];
        yield 'monthly report' => ['/statistics/reports/monthly?scope=public&year=2026&month=3', '[data-testid="stats-comparison-withheld"]'];
        yield 'transport time profile' => ['/statistics/reports/transport_time_profile?scope=public&period=all', '[data-testid="stats-comparison-withheld"]'];
    }

    #[DataProvider('pages')]
    public function testParticipantSeesThePlaceholderForASingleHospital(string $url, string $withheldSelector): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, $url);

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [1, 0],
            [$crawler->filter($withheldSelector)->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value], [data-analysis-chart-spec-value], [data-generic-analysis-chart-specs-value]')->count()],
        );
    }

    public function testParticipantSeesThePlaceholderOnTheInsightsDashboard(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsRoleUser();
        $indicationId = $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, sprintf('/statistics/insights/indications/%d?scope=public&period=all', $indicationId));

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [1, 0],
            [$crawler->filter('[data-testid="stats-comparison-withheld"]')->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value]')->count()],
        );
    }

    public function testAdministratorSeesTheFiguresForASingleHospital(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-04-15 12:00:00'));
        $client = $this->createClientAsAdministrator();
        $this->seedSingleHospital();

        $crawler = $client->request(Request::METHOD_GET, '/statistics/?scope=public&period=all');

        $this->assertResponseIsSuccessful();
        self::assertSame(
            [0, 1],
            [$crawler->filter('[data-testid="stats-comparison-withheld"]')->count(), $crawler->filter('[data-indication-dashboard-charts-payload-value]')->count()],
        );
    }

    /** @return int the normalized indication id */
    private function seedSingleHospital(): int
    {
        $user = UserFactory::createOne(['username' => 'comparison-rule-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'ComparisonRuleState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'ComparisonRuleDispatch', 'state' => $state]);
        $hospital = HospitalFactory::createOne([
            'name' => 'ComparisonRuleHospital',
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'tier' => HospitalTier::FULL,
            'location' => HospitalLocation::URBAN,
            // Not the signed-in viewer's hospital: its own hospitals have no minimum.
            'owner' => $user,
            'createdBy' => $user,
        ]);
        SpecialityFactory::createOne(['name' => 'ComparisonRuleSpec']);
        DepartmentFactory::createOne(['name' => 'ComparisonRuleDept']);
        AssignmentFactory::createOne(['name' => 'ComparisonRuleAssign']);
        IndicationRawFactory::createOne(['name' => 'ComparisonRuleRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'ComparisonRuleNorm']);
        $import = ImportFactory::createOne(['name' => 'ComparisonRuleImport', 'hospital' => $hospital, 'createdBy' => $user]);

        foreach (['2026-03-10 10:00:00', '2026-03-20 10:00:00'] as $createdAt) {
            $createdAt = new \DateTimeImmutable($createdAt);
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationNormalized' => $indication,
                'createdAt' => $createdAt,
                'arrivalAt' => $createdAt->modify('+20 minutes'),
            ]);
        }

        $this->rebuildProjectionForImports([(int) $import->getId()]);
        $this->refreshOverviewMaterializedViews();

        return (int) $indication->getId();
    }
}
