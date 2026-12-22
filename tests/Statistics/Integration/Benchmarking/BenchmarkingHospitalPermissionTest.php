<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Benchmarking;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Statistics\Application\ComparisonScopeResolver;
use App\Statistics\Application\DTO\StatisticsContext;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterInput;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Application\StatisticsFilterFactory;
use App\Statistics\Application\StatisticsScopeResolver;
use App\Statistics\UI\Application\StatisticsFilterFormChoiceProvider;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * With the benchmarking permission, the hospital scopes of a filter contain only hospitals the user may benchmark
 * (#3029). The viewer is a participant with grants for two hospitals of another owner:
 *
 * - "statistics": View + Statistics
 * - "benchmarking": View + Statistics + Benchmarking
 * - "foreign": no grant
 */
final class BenchmarkingHospitalPermissionTest extends DatabaseKernelTestCase
{
    private User $viewer;

    /** @var array<string, int> */
    private array $ids = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->viewer = $this->participant();
        $owner = $this->participant();
        foreach (['statistics', 'benchmarking', 'foreign'] as $name) {
            $this->ids[$name] = (int) HospitalFactory::createOne(['name' => $name, 'owner' => $owner])->getId();
        }
        $this->grant($this->viewer, 'statistics', [HospitalPermission::View, HospitalPermission::Statistics]);
        $this->grant($this->viewer, 'benchmarking', [HospitalPermission::View, HospitalPermission::Statistics, HospitalPermission::Benchmarking]);
    }

    #[DataProvider('hospitals')]
    public function testThePrimarySideKeepsOnlyAHospitalTheUserMayBenchmark(string $hospital, bool $kept): void
    {
        $filter = self::getContainer()->get(StatisticsFilterFactory::class)
            ->createFromInput($this->input('hospital', $this->ids[$hospital]), $this->viewer, HospitalPermission::Benchmarking);

        $this->assertScope($filter, $kept ? $this->ids[$hospital] : null);
    }

    #[DataProvider('hospitals')]
    public function testTheComparisonSideKeepsOnlyAHospitalTheUserMayBenchmark(string $hospital, bool $kept): void
    {
        $filter = self::getContainer()->get(ComparisonScopeResolver::class)->resolve(
            new Request(['comparison_scope' => 'hospital:'.$this->ids[$hospital]]),
            $this->viewer,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::AllTime),
            HospitalPermission::Benchmarking,
        );

        $this->assertScope($filter, $kept ? $this->ids[$hospital] : null);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function hospitals(): iterable
    {
        yield 'benchmarking permission' => ['benchmarking', true];
        yield 'statistics permission only' => ['statistics', false];
        yield 'no access' => ['foreign', false];
    }

    public function testMyHospitalsContainsTheHospitalsWithThePermissionOfTheFilter(): void
    {
        self::assertSame([$this->ids['statistics'], $this->ids['benchmarking']], $this->myHospitalIds(HospitalPermission::Statistics));
        self::assertSame([$this->ids['benchmarking']], $this->myHospitalIds(HospitalPermission::Benchmarking));
    }

    public function testWithoutAnyHospitalToBenchmarkTheScopeIsPublic(): void
    {
        $viewer = $this->participant();
        $this->grant($viewer, 'statistics', [HospitalPermission::View, HospitalPermission::Statistics]);
        $factory = self::getContainer()->get(StatisticsFilterFactory::class);

        foreach ([$this->input('hospital', $this->ids['statistics']), $this->input('my_hospitals')] as $input) {
            $filter = $factory->createFromInput($input, $viewer, HospitalPermission::Benchmarking);

            self::assertSame(StatisticsFilterScope::Public, $filter->scope);
            self::assertTrue($filter->requiresPublicRedirect);
        }

        $choices = self::getContainer()->get(StatisticsFilterFormChoiceProvider::class);
        self::assertArrayHasKey('my_hospitals', $choices->scopePrimaryChoices($viewer, 'en'));
        self::assertArrayNotHasKey('my_hospitals', $choices->scopePrimaryChoices($viewer, 'en', hospitalPermission: HospitalPermission::Benchmarking));
    }

    private function assertScope(StatisticsFilter $filter, ?int $hospitalId): void
    {
        self::assertSame(null === $hospitalId ? StatisticsFilterScope::MyHospitals : StatisticsFilterScope::Hospital, $filter->scope);
        self::assertSame($hospitalId, $filter->hospitalId);
    }

    /**
     * @return list<int>|null
     */
    private function myHospitalIds(HospitalPermission $permission): ?array
    {
        $filter = self::getContainer()->get(StatisticsFilterFactory::class)
            ->createFromInput($this->input('my_hospitals'), $this->viewer, $permission);
        $ids = self::getContainer()->get(StatisticsScopeResolver::class)
            ->resolveCriteria(new StatisticsContext($this->viewer, $filter))->hospitalIds;
        if (null !== $ids) {
            sort($ids);
        }

        return $ids;
    }

    private function input(string $scope, ?int $hospitalId = null): StatisticsFilterInput
    {
        return new StatisticsFilterInput($scope, (string) $hospitalId, '', '', '', 'all', null, null, null, true);
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    /**
     * @param list<HospitalPermission> $permissions
     */
    private function grant(User $user, string $hospital, array $permissions): void
    {
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::find($this->ids[$hospital]),
            'user' => $user,
            'permissions' => HospitalPermissionMask::fromPermissions($permissions),
        ]);
    }
}
