<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\PublicAnalysis;

use App\Statistics\AnalysisExplorer\Application\PublicAnalysis\PublicAnalysisPolicy;
use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicAnalysisPolicyTest extends TestCase
{
    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('allowedQueries')]
    public function testAllowsPublicViewsOfUsers(array $query): void
    {
        self::assertTrue(new PublicAnalysisPolicy()->allows($this->view($query)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function allowedQueries(): iterable
    {
        yield 'all allocations' => [[]];
        yield 'two dimensions' => [['columns' => ['dimension' => 'gender', 'grain' => 'total']]];
        yield 'state' => [['scope' => ['group' => 'state', 'detail' => '1']]];
        yield 'dispatch area' => [['scope' => ['group' => 'dispatch_area', 'detail' => '1']]];
        yield 'cohort' => [['scope' => ['group' => 'hospital_cohort', 'detail' => 'urban_full']]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('rejectedQueries')]
    public function testRejectsWhatMustNotBePublic(array $query): void
    {
        self::assertFalse(new PublicAnalysisPolicy()->allows($this->view($query)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function rejectedQueries(): iterable
    {
        yield 'own hospitals' => [['scope' => ['group' => 'my_hospitals', 'detail' => null]]];
        yield 'a single hospital' => [['scope' => ['group' => 'my_hospitals', 'detail' => '7']]];
        yield 'by hospital' => [['rows' => ['dimension' => 'hospital', 'grain' => 'total']]];
        yield 'by state' => [['rows' => ['dimension' => 'state', 'grain' => 'total']]];
        yield 'by dispatch area in the columns' => [['columns' => ['dimension' => 'dispatchArea', 'grain' => 'total']]];
        yield 'plugin dimension' => [['rows' => ['dimension' => 'ed_visit.triage', 'grain' => 'total']]];
        yield 'plugin measure' => [['measure' => 'ed_visit.stay']];
        yield 'filter' => [['filters' => [['dimensionKey' => 'gender', 'operator' => 'equals', 'value' => 1]]]];
        yield 'reference hospitals' => [['referenceHospitals' => [7]]];
        yield 'no rows' => [['rows' => null]];
    }

    public function testRejectsTheHospitalsDataSource(): void
    {
        self::assertFalse(new PublicAnalysisPolicy()->allows($this->view([], dataSource: 'hospitals')));
    }

    public function testRejectsSystemViews(): void
    {
        self::assertFalse(new PublicAnalysisPolicy()->allows($this->view([], isSystem: true)));
    }

    public function testRejectsPrivateViews(): void
    {
        self::assertFalse(new PublicAnalysisPolicy()->allows($this->view([], visibility: AnalysisViewVisibility::Private)));
    }

    /**
     * @param array<string, mixed> $query
     */
    private function view(
        array $query,
        string $dataSource = 'allocations',
        bool $isSystem = false,
        AnalysisViewVisibility $visibility = AnalysisViewVisibility::Public,
    ): SavedExplorerView {
        return new SavedExplorerView(
            slug: null,
            title: 'View',
            category: 'custom',
            configJson: [
                'dataSource' => $dataSource,
                'query' => $query + [
                    'scope' => ['group' => 'public', 'detail' => null],
                    'referenceHospitals' => [],
                    'measure' => null,
                    'rows' => ['dimension' => 'age_group', 'grain' => 'total'],
                    'columns' => null,
                    'filters' => [],
                ],
            ],
            isSystem: $isSystem,
            visibility: $visibility,
        );
    }
}
