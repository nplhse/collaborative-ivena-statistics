<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\LiveComponent\AnalysisExplorer;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\AnalysisExplorer\Application\DefaultAnalysisViewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\User\Domain\Factory\UserFactory;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The hospital permission lookups of one Explorer Live action in the scope "my hospitals" run once per user and
 * permission, not once per caller (#1194). The grant query and the owner query cannot change their result within the request.
 */
final class AnalysisExplorerShellPermissionQueryCountTest extends AnalysisExplorerShellTestCase
{
    /** One lookup per permission the request asks for: Statistics and Benchmarking (before #1194: 39). */
    private const int OWNER_LOOKUPS = 2;

    /** The same two; the hospital choice list of the filter form reuses them since #2313 (before #1194: 40, before #2313: 3). */
    private const int GRANT_LOOKUPS = 2;

    public function testApplyEditInMyHospitalsLooksUpThePermissionsOncePerPermission(): void
    {
        $client = self::createClient();
        $stateEntity = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $stateEntity]);
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'], 'locale' => 'en']);
        HospitalFactory::createOne(['owner' => $user, 'state' => $stateEntity, 'dispatchArea' => $dispatchArea]);
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $stateEntity, 'dispatchArea' => $dispatchArea]),
            'user' => $user,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View, HospitalPermission::Statistics]),
        ]);
        $filter = new StatisticsFilter(
            scope: StatisticsFilterScope::MyHospitals,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        );
        $configState = self::getContainer()->get(ExplorerConfigMapper::class)->toStateArray(
            self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault($filter),
        );
        $component = $this->createLiveComponent('AnalysisExplorerShell', [
            'appliedConfigState' => $configState,
            'locale' => 'en',
            'libraryUrl' => '/statistics/analysis/library',
        ], $client)->actingAs($user);
        $component->render();
        $component->call('openEdit');
        $formName = $this->formName($component->render());
        $client->enableProfiler();

        $component->submitForm($this->formPayload($formName, ['chartType' => 'line', 'scopePeriod' => ['scopeGroup' => 'my_hospitals', 'period' => 'last_12_months']]), 'applyEdit');

        $sql = $this->executedSql($client);
        self::assertSame(self::GRANT_LOOKUPS, $this->countMatching($sql, '/FROM hospital_access_grant \w+ WHERE \w+\.user_id = \?/'));
        self::assertSame(self::OWNER_LOOKUPS, $this->countMatching($sql, '/^SELECT \w+\.id AS \w+ FROM hospital \w+ WHERE \(?\w+\.owner_id = \?/'));
    }

    /**
     * @return list<string>
     */
    private function executedSql(KernelBrowser $client): array
    {
        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        $sql = [];
        foreach ($collector->getQueries() as $queries) {
            foreach ($queries as $query) {
                $sql[] = (string) $query['sql'];
            }
        }

        return $sql;
    }

    /**
     * @param list<string> $sql
     */
    private function countMatching(array $sql, string $pattern): int
    {
        return \count(array_filter($sql, static fn (string $statement): bool => 1 === preg_match($pattern, $statement)));
    }
}
