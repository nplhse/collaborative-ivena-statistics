<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\AnalysisExplorer;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Kernel;
use App\Statistics\AnalysisExplorer\Application\SavedExplorerViewLoader;
use App\Statistics\AnalysisExplorer\Application\SavedExplorerViewLoadResult;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\Tests\Support\Kernel\KernelWithoutEncounterSchemas;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * A saved view that uses a dimension of a plugin, while the plugin is removed and after its return (ADR 059, section 9).
 */
#[ResetDatabase]
final class RemovedPluginSavedViewTest extends KernelTestCase
{
    use EncounterTestFixtures;

    public function testAViewKeepsItsAnalysisWhileThePluginIsRemoved(): void
    {
        $this->restart(Kernel::class);
        $viewer = $this->user();
        $hospital = $this->hospital($viewer);
        $this->encounterGrant($hospital, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');
        $config = $this->config((int) $hospital->getId());
        $view = new SavedExplorerView(slug: 'stay-view', title: 'Stay view', category: 'Test', configJson: $config);
        $view->setCreatedBy($viewer);
        self::getContainer()->get(SavedExplorerViewRepository::class)->save($view);
        $viewerId = (int) $viewer->getId();
        self::assertFalse($this->load($viewerId)->usedFallback);

        $this->restart(KernelWithoutEncounterSchemas::class);
        $removed = $this->load($viewerId);
        self::assertTrue($removed->usedFallback);
        self::assertSame(['stats.analysis_explorer.saved_view.unavailable'], $removed->warnings);
        self::assertSame('time', $removed->state['query']['rows']['dimension']);
        self::assertSame('Stay view', $removed->view?->getTitle());
        self::assertSame($config, $removed->view->getConfigJson());

        $this->restart(Kernel::class);
        $returned = $this->load($viewerId);
        self::assertFalse($returned->usedFallback);
        self::assertSame([], $returned->warnings);
        self::assertSame('inpatient_stay.length_of_stay_class', $returned->state['query']['rows']['dimension']);
    }

    /**
     * Boots the application with or without the plugin on the same database.
     *
     * @param class-string<Kernel> $kernel
     */
    private function restart(string $kernel): void
    {
        self::ensureKernelShutdown();
        self::$class = $kernel;
        self::bootKernel();
    }

    private function load(int $viewerId): SavedExplorerViewLoadResult
    {
        return self::getContainer()->get(SavedExplorerViewLoader::class)->load('stay-view', new StatisticsFilter(
            scope: StatisticsFilterScope::Public,
            hospitalId: null,
            cohortType: null,
            period: StatisticsFilterPeriod::AllTime,
        ), $this->entityManager()->find(User::class, $viewerId));
    }

    /**
     * @return array<string, mixed>
     */
    private function config(int $hospitalId): array
    {
        return [
            'schemaVersion' => 5,
            'dataSource' => 'allocations',
            'query' => [
                'scope' => ['group' => 'my_hospitals', 'detail' => (string) $hospitalId],
                'period' => ['type' => 'last_12_months', 'year' => null, 'quarter' => null, 'month' => null],
                'metrics' => ['allocation_count'],
                'visualMetric' => 'allocation_count',
                'rows' => ['dimension' => 'inpatient_stay.length_of_stay_class', 'grain' => 'total'],
            ],
            'presentation' => ['chartType' => 'bar'],
            'title' => 'Stay view',
        ];
    }
}
