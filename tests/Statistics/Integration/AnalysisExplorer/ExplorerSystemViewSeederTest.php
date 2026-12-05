<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewDefinitions;
use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewSeeder;
use App\Statistics\AnalysisExplorer\Domain\Enum\ChartPresentationType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ExplorerSystemViewSeederTest extends KernelTestCase
{
    public function testAllDefinitionsBuildValidViewConfig(): void
    {
        self::bootKernel();

        $mapper = self::getContainer()->get(ExplorerConfigMapper::class);
        self::assertInstanceOf(ExplorerConfigMapper::class, $mapper);

        $filterState = [
            'scope' => ['group' => 'public', 'detail' => null],
            'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
        ];

        foreach (ExplorerSystemViewDefinitions::all() as $definition) {
            $preferences = $definition['preferences'];
            $preferences['title'] = ExplorerSystemViewSeeder::titleKey($definition['slug']);
            $config = $mapper->buildViewConfig($filterState, $preferences, null);

            self::assertSame(ExplorerSystemViewSeeder::titleKey($definition['slug']), $config->title, $definition['slug']);
            self::assertNotEmpty($config->metricKeys, $definition['slug']);

            if ('box_plot' === ($definition['preferences']['chartType'] ?? null)) {
                self::assertTrue($config->visualMetricKey->isDistributionProfile(), $definition['slug']);
                self::assertSame(ChartPresentationType::BoxPlot, $config->presentation->chartType, $definition['slug']);
            }
        }
    }
}
