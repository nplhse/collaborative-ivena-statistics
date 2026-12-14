<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\UI\Http\Controller\StatisticsPageQueryKeys;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelBuilder;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;

/**
 * Menus and headings shared by the statistics pages and the comparison side of the benchmark page. Which hospitals
 * a user may pick is decided by the page factories (see their access tests); here they are passed in.
 */
final class StatisticsPageViewModelBuilderTest extends DatabaseKernelTestCase
{
    private StatisticsPageViewModelBuilder $builder;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->builder = self::getContainer()->get(StatisticsPageViewModelBuilder::class);
    }

    public function testBuildsPublicScopeViewModel(): void
    {
        $model = $this->builder->build(
            new Request(query: ['scope' => 'public', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            null,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            false,
            [],
        );

        self::assertFalse($model->showScopeSecondaryPicker);
        self::assertSame('public', $model->scopePrimaryMenu[0]['key']);
        self::assertTrue($model->scopePrimaryMenu[0]['active']);
        self::assertNotEmpty($model->periodUrls);
    }

    public function testBuildsMonthPeriodHeading(): void
    {
        $model = $this->builder->build(
            new Request(query: ['scope' => 'public', 'period' => 'month', 'year' => '2024', 'month' => '3']),
            'app_stats_dashboard',
            null,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month, 2024, 3),
            StatisticsPageQueryKeys::primary(),
            false,
            [],
        );

        self::assertStringContainsString('2024', $model->headingPeriod);
    }

    /**
     * @return iterable<string, array{StatisticsPageQueryKeys, string, string}>
     */
    public static function queryKeysProvider(): iterable
    {
        yield 'primary filter' => [StatisticsPageQueryKeys::primary(), '', 'comparison_period=all'];
        yield 'comparison filter' => [StatisticsPageQueryKeys::comparison(), 'comparison_', 'period=last_12_months'];
    }

    #[DataProvider('queryKeysProvider')]
    public function testWritesScopeAndPeriodUrlsToTheGivenQueryKeys(
        StatisticsPageQueryKeys $keys,
        string $prefix,
        string $otherFilterParameter,
    ): void {
        $model = $this->builder->build(
            new Request(query: ['scope' => 'public', 'period' => 'last_12_months', 'comparison_period' => 'all']),
            'app_stats_benchmarking',
            null,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Month, 2024, 5),
            $keys,
            false,
            [],
        );

        self::assertStringContainsString($prefix.'scope=public', $model->scopeUrls['public']);
        self::assertStringContainsString($prefix.'period=month', $model->periodUrls['month']);
        self::assertStringContainsString($prefix.'year=2024', $model->periodUrls['month']);
        self::assertStringContainsString($prefix.'month=5', $model->periodUrls['month']);
        self::assertStringContainsString($prefix.'period=quarter', $model->periodUrls['quarter']);
        self::assertStringContainsString($prefix.'quarter=2', $model->periodUrls['quarter']);
        self::assertStringContainsString($otherFilterParameter, $model->periodUrls['month']);
    }

    public function testParticipantSeesMyHospitalsLabel(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $model = $this->builder->build(
            new Request(query: ['scope' => 'my_hospitals', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            $user,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            true,
            [['id' => 1, 'name' => 'Hospital A'], ['id' => 2, 'name' => 'Hospital B']],
        );

        self::assertSame('My hospitals', $this->menuLabel($model->scopePrimaryMenu, 'my_hospitals_group'));
    }

    public function testAdminSeesHospitalsLabel(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);

        $model = $this->builder->build(
            new Request(query: ['scope' => 'my_hospitals', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            $user,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            true,
            [['id' => 1, 'name' => 'Hospital A'], ['id' => 2, 'name' => 'Hospital B']],
        );

        self::assertSame('Hospitals', $this->menuLabel($model->scopePrimaryMenu, 'my_hospitals_group'));
    }

    public function testDualRoleUserSeesHospitalsLabelAndAllHospitalsInSecondary(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT']]);

        $model = $this->builder->build(
            new Request(query: ['scope' => 'my_hospitals', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            $user,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            true,
            [['id' => 1, 'name' => 'Hospital A'], ['id' => 2, 'name' => 'Hospital B'], ['id' => 3, 'name' => 'Hospital C']],
        );

        self::assertSame('Hospitals', $this->menuLabel($model->scopePrimaryMenu, 'my_hospitals_group'));
        self::assertTrue($model->showScopeSecondaryPicker);
        self::assertCount(4, $model->scopeSecondaryMenu);
    }

    public function testSelectedHospitalLinksToTheGivenQueryKeysAndNamesTheHeading(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $model = $this->builder->build(
            new Request(query: ['comparison_scope' => 'hospital', 'comparison_hospital' => '1']),
            'app_stats_benchmarking',
            $user,
            new StatisticsFilter(StatisticsFilterScope::Hospital, 1, null, StatisticsFilterPeriod::AllTime),
            StatisticsPageQueryKeys::comparison(),
            true,
            [['id' => 1, 'name' => 'Hospital A'], ['id' => 2, 'name' => 'Hospital B']],
        );

        self::assertTrue($model->showScopeSecondaryPicker);
        self::assertCount(3, $model->scopeSecondaryMenu);
        self::assertStringContainsString('comparison_hospital=2', $model->hospitalUrls[2]);
        self::assertSame('Hospital: Hospital A', $model->headingScope);
    }

    public function testShowsUnscopedHintForParticipantWithoutLinkedHospitalsOnMyHospitalsScope(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);

        $model = $this->builder->build(
            new Request(query: ['scope' => 'my_hospitals', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            $user,
            new StatisticsFilter(StatisticsFilterScope::MyHospitals, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            true,
            [],
        );

        self::assertTrue($model->showUnscopedHint);
        self::assertSame('All assignments', $model->headingScope);
    }

    public function testHasNoMyHospitalsMenuEntryWhenHospitalScopesAreNotAllowed(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $model = $this->builder->build(
            new Request(query: ['scope' => 'public', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            $user,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months),
            StatisticsPageQueryKeys::primary(),
            false,
            [],
        );

        self::assertFalse($this->hasMenuKey($model->scopePrimaryMenu, 'my_hospitals_group'));
    }

    /**
     * @param list<array{key: string, label: string, url: string, active: bool}> $menu
     */
    private function hasMenuKey(array $menu, string $key): bool
    {
        return array_any($menu, fn (array $item): bool => $item['key'] === $key);
    }

    /**
     * @param list<array{key: string, label: string, url: string, active: bool}> $menu
     */
    private function menuLabel(array $menu, string $key): string
    {
        foreach ($menu as $item) {
            if ($item['key'] === $key) {
                return $item['label'];
            }
        }

        throw new \RuntimeException(sprintf('Menu key "%s" not found.', $key));
    }
}
