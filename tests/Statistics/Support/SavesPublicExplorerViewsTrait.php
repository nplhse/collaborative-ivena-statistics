<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\Statistics\Infrastructure\Repository\SavedExplorerViewRepository;
use App\User\Domain\Entity\User;

/**
 * Saves a public explorer view that may appear on public pages (#1801): allocations by urgency in March 2024.
 */
trait SavesPublicExplorerViewsTrait
{
    /**
     * @param array<string, mixed> $query replaces parts of the stored query
     */
    protected function savePublicView(
        array $query = [],
        string $title = 'Urgency in March',
        ?User $creator = null,
        AnalysisViewVisibility $visibility = AnalysisViewVisibility::Public,
        bool $isSystem = false,
    ): int {
        $view = new SavedExplorerView(
            slug: null,
            title: $title,
            category: 'custom',
            configJson: [
                'schemaVersion' => 5,
                'dataSource' => 'allocations',
                'query' => $query + [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'period' => ['type' => 'month', 'year' => 2024, 'quarter' => null, 'month' => 3],
                    'hospitalPopulation' => 'participating',
                    'referenceHospitals' => [],
                    'metrics' => ['allocation_count'],
                    'visualMetric' => 'allocation_count',
                    'measure' => null,
                    'rows' => ['dimension' => 'urgency', 'grain' => 'total'],
                    'columns' => null,
                    'filters' => [],
                ],
                'presentation' => ['chartType' => 'bar', 'tableLayout' => 'flat', 'chartRowLimit' => 'all'],
                'title' => $title,
            ],
            isSystem: $isSystem,
            visibility: $visibility,
        );
        if ($creator instanceof User) {
            $view->setCreatedBy($creator);
        }
        static::getContainer()->get(SavedExplorerViewRepository::class)->save($view);

        return (int) $view->getId();
    }
}
