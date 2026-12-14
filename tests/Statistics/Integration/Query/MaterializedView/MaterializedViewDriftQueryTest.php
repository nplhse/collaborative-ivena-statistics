<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\MaterializedView;

use App\Statistics\Infrastructure\Query\MaterializedView\MaterializedViewDriftQuery;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\MaterializedView\RefreshesStatisticsMaterializedViewsTrait;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Group;

/**
 * mv_projection_state_hospital_count counts the hospitals per state in the projection. The view drifts in both
 * directions: a projection row the view does not have yet, and a view row the projection no longer gives.
 */
#[Group('materialized-view')]
final class MaterializedViewDriftQueryTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;
    use RefreshesStatisticsMaterializedViewsTrait;

    private const string VIEW = 'mv_projection_state_hospital_count';

    public function testARefreshedViewHasNotDrifted(): void
    {
        $this->insertProjectionRow('2025-06-15 10:00:00', ['state_id' => 3, 'hospital_id' => 11]);
        $this->refreshStatisticsMaterializedViews();

        self::assertFalse($this->query()->hasDrifted(self::VIEW));
    }

    public function testAProjectionRowMissingInTheViewIsDrift(): void
    {
        $this->refreshStatisticsMaterializedViews();
        $this->insertProjectionRow('2025-06-15 10:00:00', ['state_id' => 3, 'hospital_id' => 11]);

        self::assertTrue($this->query()->hasDrifted(self::VIEW));
    }

    public function testAViewRowTheProjectionNoLongerGivesIsDrift(): void
    {
        $this->insertProjectionRow('2025-06-15 10:00:00', ['state_id' => 3, 'hospital_id' => 11]);
        $this->refreshStatisticsMaterializedViews();
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM allocation_stats_projection');

        self::assertTrue($this->query()->hasDrifted(self::VIEW));
    }

    public function testAViewWithoutDefinitionCountsAsDrifted(): void
    {
        self::assertTrue($this->query()->hasDrifted('mv_does_not_exist'));
    }

    private function query(): MaterializedViewDriftQuery
    {
        return self::getContainer()->get(MaterializedViewDriftQuery::class);
    }
}
