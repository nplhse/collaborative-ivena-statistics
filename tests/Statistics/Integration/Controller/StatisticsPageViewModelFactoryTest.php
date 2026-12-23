<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Controller;

use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\UI\Http\Controller\StatisticsPageViewModelFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsPageViewModelFactoryTest extends DatabaseKernelTestCase
{
    public function testBuildsScopeAndPeriodUrlsWithPrimaryKeys(): void
    {
        self::bootKernel();
        $factory = self::getContainer()->get(StatisticsPageViewModelFactory::class);

        $model = $factory->create(
            new Request(query: ['scope' => 'public', 'period' => 'last_12_months']),
            'app_stats_dashboard',
            null,
            new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Year, 2024),
        );

        self::assertStringContainsString('scope=public', $model->scopePrimaryMenu[0]['url']);
        self::assertStringNotContainsString('comparison_', $model->scopePrimaryMenu[0]['url']);
        self::assertStringContainsString('period=year', $model->periodUrls['year']);
        self::assertStringContainsString('year=2024', $model->periodUrls['year']);
        self::assertStringNotContainsString('comparison_', $model->periodUrls['year']);
    }
}
