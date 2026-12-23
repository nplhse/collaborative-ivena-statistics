<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Functional\LiveComponent\AnalysisExplorer;

use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Statistics\AnalysisExplorer\Application\DefaultAnalysisViewFactory;
use App\Statistics\AnalysisExplorer\Application\ExplorerConfigMapper;
use App\Statistics\Application\DTO\StatisticsFilter;
use App\Statistics\Application\DTO\StatisticsFilterPeriod;
use App\Statistics\Application\DTO\StatisticsFilterScope;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * Filters by the dimensions of the test plugin `inpatient_stay` in the drawer (ADR 059).
 */
final class AnalysisExplorerShellPluginFilterTest extends AnalysisExplorerShellTestCase
{
    use EncounterTestFixtures;

    private const string SECTION = '[data-testid="stats-analysis-explorer-filter-section-inpatient_stay"]';

    private const array LINKED = ['dimensionKey' => 'inpatient_stay.linkage', 'operator' => 'equals', 'value' => 'linked'];

    public function testAViewerWithTheGrantSetsAndRemovesAPluginFilter(): void
    {
        $viewer = $this->user();
        $hospital = $this->hospital($viewer);
        $this->encounterGrant($hospital, $viewer, [EncounterGrantAction::ViewCases], 'inpatient_stay');

        $component = $this->shell($viewer, (int) $hospital->getId());
        $component->call('openEdit');
        $render = $component->render();
        self::assertCount(1, $render->crawler()->filter(self::SECTION));

        $component
            ->submitForm($this->formPayload($this->formName($render), [
                'scopePeriod' => ['scopeGroup' => 'my_hospitals', 'scopeDetail' => (string) $hospital->getId(), 'period' => 'last_12_months'],
                'pluginFilters' => ['inpatient_stay-linkage' => 'linked', 'inpatient_stay-length_of_stay_class' => ''],
            ]))
            ->call('applyEdit');
        self::assertSame([self::LINKED], $this->filters($component));

        $component->call('removeAnalysisFilter', ['dimension' => 'inpatient_stay.linkage']);
        self::assertSame([], $this->filters($component));
    }

    public function testWithoutTheGrantTheDrawerOffersNoPluginFilterAndASubmittedOneIsIgnored(): void
    {
        $viewer = $this->user();
        $hospital = $this->hospital($viewer);

        $component = $this->shell($viewer, (int) $hospital->getId(), [self::LINKED]);
        $component->call('openEdit');
        $render = $component->render();
        self::assertCount(0, $render->crawler()->filter(self::SECTION));

        $component
            ->submitForm($this->formPayload($this->formName($render), [
                'scopePeriod' => ['scopeGroup' => 'my_hospitals', 'scopeDetail' => (string) $hospital->getId(), 'period' => 'last_12_months'],
                'pluginFilters' => ['inpatient_stay-linkage' => 'linked'],
            ]))
            ->call('applyEdit');
        self::assertFalse($component->component()->isEditOpen);
        self::assertSame([], $this->filters($component));
    }

    /**
     * @param list<array<string, string>> $filters
     */
    private function shell(User $viewer, int $hospitalId, array $filters = []): TestLiveComponent
    {
        $config = self::getContainer()->get(DefaultAnalysisViewFactory::class)->createDefault(new StatisticsFilter(
            scope: StatisticsFilterScope::Hospital,
            hospitalId: $hospitalId,
            cohortType: null,
            period: StatisticsFilterPeriod::Last12Months,
        ));
        $state = self::getContainer()->get(ExplorerConfigMapper::class)->toStateArray($config);
        $state['query']['filters'] = $filters;

        return $this->createLiveComponent('AnalysisExplorerShell', [
            'appliedConfigState' => $state,
            'locale' => 'en',
            'libraryUrl' => '/statistics/analysis/library',
        ])->actingAs($viewer);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function filters(TestLiveComponent $component): array
    {
        return $component->component()->appliedConfigState['query']['filters'] ?? [];
    }
}
