<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application;

use App\Statistics\AnalysisExplorer\Application\ExplorerSystemViewDefinitions;
use PHPUnit\Framework\TestCase;

final class ExplorerSystemViewDefinitionsTest extends TestCase
{
    private const int EXPECTED_SYSTEM_VIEW_COUNT = 44;

    public function testDefinitionsCountMatchesLibraryStandardSet(): void
    {
        self::assertCount(self::EXPECTED_SYSTEM_VIEW_COUNT, ExplorerSystemViewDefinitions::all());
    }

    public function testDefinitionsHaveUniqueSlugs(): void
    {
        $slugs = $this->slugs();

        self::assertCount(\count($slugs), array_unique($slugs));
    }

    public function testEveryDefinitionBelongsToALibraryCategory(): void
    {
        $categories = array_values(array_unique(array_column(ExplorerSystemViewDefinitions::all(), 'category')));

        self::assertEqualsCanonicalizing(['Allocations', 'Hospitals'], $categories);
    }

    public function testNewHeatmapAndHospitalLocationSeedsArePresent(): void
    {
        $slugs = $this->slugs();

        self::assertContains('allocations-weekday-by-day-time-heatmap', $slugs);
        self::assertContains('allocations-weekday-by-shift-heatmap', $slugs);
        self::assertContains('allocations-by-hour', $slugs);
        self::assertContains('transport-time-bucket-distribution', $slugs);
        self::assertContains('overview-clinical-resources', $slugs);
        self::assertContains('overview-clinical-features', $slugs);
        self::assertContains('clinical-resources-by-gender', $slugs);
        self::assertContains('clinical-features-by-urgency', $slugs);
        self::assertContains('beds-distribution-by-location', $slugs);
        self::assertContains('cpr-distribution', $slugs);
    }

    /**
     * @return list<string>
     */
    private function slugs(): array
    {
        return array_column(ExplorerSystemViewDefinitions::all(), 'slug');
    }
}
