<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\AnalysisAxisResolver;
use App\Statistics\AnalysisExplorer\Application\AnalysisViewConfigNormalizer;
use App\Statistics\AnalysisExplorer\Application\AnalysisViewConfigValidator;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisFilterMapper;
use App\Statistics\AnalysisExplorer\Application\ExplorerAnalysisFilterPolicy;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantConfigFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantConfigResolver;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantFilters;
use App\Statistics\AnalysisExplorer\Application\ExplorerAssistantQuery;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigPreviewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerTableLayoutResolver;
use App\Statistics\AnalysisExplorer\Application\ExplorerTitleFactory;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDataSourceKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisDimensionKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\AnalysisMetricKey;
use App\Statistics\AnalysisExplorer\Domain\Enum\ExplorerAssistantGoal;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Tests\Statistics\Support\AnalysisExplorerTestSupport;
use App\Tests\Statistics\Support\ExplorerDimensionLabelTestSupport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExplorerAssistantConfigResolverTest extends TestCase
{
    use ExplorerDimensionLabelTestSupport;

    use AnalysisExplorerTestSupport;

    public function testAReadyGuideResolvesToTheNormalizedConfig(): void
    {
        $config = $this->resolver()->resolve($this->query(ExplorerAssistantGoal::Distribution, AnalysisDimensionKey::Weekday), $this->filter());

        self::assertNotNull($config);
        self::assertSame(AnalysisDimensionKey::Weekday->value, $config->rowAxis->dimensionKey);
        self::assertSame(AnalysisMetricKey::AllocationCount, $config->visualMetricKey);
    }

    /**
     * @return iterable<string, array{ExplorerAssistantQuery}>
     */
    public static function unresolvableGuides(): iterable
    {
        yield 'no row' => [self::query(ExplorerAssistantGoal::Distribution, null)];
        yield 'hospital tier rows of allocations' => [self::query(ExplorerAssistantGoal::Distribution, AnalysisDimensionKey::HospitalTier)];
        yield 'hospital tier columns of allocations' => [self::query(ExplorerAssistantGoal::Matrix, AnalysisDimensionKey::Weekday, AnalysisDimensionKey::HospitalTier)];
        yield 'hospitals with an allocation filter' => [self::query(
            ExplorerAssistantGoal::Distribution,
            AnalysisDimensionKey::HospitalTier,
            metric: AnalysisMetricKey::HospitalCount,
            dataSource: AnalysisDataSourceKey::Hospitals,
            filters: new ExplorerAssistantFilters(departmentId: 1),
        )];
    }

    #[DataProvider('unresolvableGuides')]
    public function testAGuideTheNormalizerCanNoLongerMatchIsDropped(ExplorerAssistantQuery $query): void
    {
        self::assertNull($this->resolver()->resolve($query, $this->filter()));
    }

    private function resolver(): ExplorerAssistantConfigResolver
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id): string => $id);
        $titleFactory = new ExplorerTitleFactory($this->explorerDimensionLabels($translator), $this->explorerMetricLabels($translator), $translator);

        return new ExplorerAssistantConfigResolver(
            new ExplorerAssistantConfigFactory($titleFactory, new ExplorerTableLayoutResolver(), new ExplorerAnalysisFilterMapper()),
            new AnalysisViewConfigNormalizer(
                $this->createDataSourceCapabilitiesRegistry(),
                $titleFactory,
                new AnalysisAxisResolver(),
                new ExplorerConfigPreviewFactory(),
                $this->createExplorerMetricCapabilityPolicy(),
                new ExplorerAnalysisFilterPolicy(),
                $this->createSecurityWithoutUser(),
            ),
            new AnalysisViewConfigValidator(
                $this->createDataSourceCapabilitiesRegistry(),
                $this->createExplorerMetricCapabilityPolicy(),
                $this->createSecurityWithoutUser(),
            ),
        );
    }

    private static function query(
        ExplorerAssistantGoal $goal,
        ?AnalysisDimensionKey $row,
        ?AnalysisDimensionKey $column = null,
        AnalysisMetricKey $metric = AnalysisMetricKey::AllocationCount,
        AnalysisDataSourceKey $dataSource = AnalysisDataSourceKey::Allocations,
        ?ExplorerAssistantFilters $filters = null,
    ): ExplorerAssistantQuery {
        return new ExplorerAssistantQuery($goal, $row, $column, null, null, $metric, $dataSource, $filters ?? ExplorerAssistantFilters::none(), false);
    }

    private function filter(): StatisticsFilter
    {
        return new StatisticsFilter(StatisticsFilterScope::Public, null, null, StatisticsFilterPeriod::Last12Months);
    }
}
