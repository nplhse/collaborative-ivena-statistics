<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Benchmarking;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Benchmarking\UI\Http\Controller\BenchmarkComparisonPageViewModelFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\HttpFoundation\Request;

/**
 * Which hospitals the comparison side of the benchmark page offers (benchmarking permission). The menus and headings
 * themselves are covered by StatisticsPageViewModelBuilderTest.
 */
final class BenchmarkComparisonPageViewModelFactoryAccessTest extends DatabaseKernelTestCase
{
    private BenchmarkComparisonPageViewModelFactory $factory;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->factory = self::getContainer()->get(BenchmarkComparisonPageViewModelFactory::class);
    }

    public function testParticipantSeesMyHospitalsMenuAndDualHospitalPicker(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        $hospitalA = HospitalFactory::createOne(['name' => 'Comparison Hospital A', 'owner' => $user]);
        HospitalFactory::createOne(['name' => 'Comparison Hospital B', 'owner' => $user]);

        $model = $this->factory->create(
            new Request(query: [
                'scope' => 'my_hospitals',
                'comparison_scope' => 'hospital',
                'comparison_hospital' => (string) $hospitalA->getId(),
            ]),
            'app_stats_benchmarking',
            $user,
            new StatisticsFilter(
                StatisticsFilterScope::Hospital,
                $hospitalA->getId(),
                null,
                StatisticsFilterPeriod::AllTime,
            ),
        );

        self::assertTrue($this->hasMenuKey($model->scopePrimaryMenu, 'my_hospitals_group'));
        self::assertTrue($model->showScopeSecondaryPicker);
        self::assertCount(3, $model->scopeSecondaryMenu);
        self::assertSame('Hospital: Comparison Hospital A', $model->headingScope);
    }

    public function testUserWithoutParticipantHasNoMyHospitalsMenuEntry(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $model = $this->factory->create(
            new Request(query: ['comparison_scope' => 'public']),
            'app_stats_benchmarking',
            $user,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
        );

        self::assertFalse($this->hasMenuKey($model->scopePrimaryMenu, 'my_hospitals_group'));
        self::assertSame([], $model->accessibleHospitals);
    }

    public function testAdminSeesHospitalsInComparisonScopeMenu(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        StateFactory::createOne();
        DispatchAreaFactory::createOne();
        HospitalFactory::createMany(2);

        $model = $this->factory->create(
            new Request(query: ['comparison_scope' => 'my_hospitals']),
            'app_stats_benchmarking',
            $user,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
        );

        self::assertTrue($this->hasMenuKey($model->scopePrimaryMenu, 'my_hospitals_group'));
        self::assertCount(2, $model->accessibleHospitals);
    }

    /**
     * @param list<array{key: string, label: string, url: string, active: bool}> $menu
     */
    private function hasMenuKey(array $menu, string $key): bool
    {
        return array_any($menu, fn (array $item): bool => $item['key'] === $key);
    }
}
