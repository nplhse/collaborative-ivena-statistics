<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\Privacy;

use App\Statistics\Infrastructure\Query\Privacy\DualSideHospitals;
use App\Statistics\Infrastructure\Query\Privacy\HospitalBreakdown;
use App\Statistics\Infrastructure\Query\Privacy\SliceBranchSql;
use App\Tests\Statistics\Support\InsertsProjectionRowsTrait;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\DBAL\Connection;

/**
 * The hospitals behind aggregated cells (#1858). Fixture, side A = state 1, side B = state 2:
 *
 * | hospital | state | gender | CPR | rows |
 * |---|---|---|---|---|
 * | 101 | 1 | male (1) | yes | 1 |
 * | 101 | 1 | male (1) | no | 1 |
 * | 102 | 2 | female (2) | no | 1 |
 * | 103 | 2 | male (1) | yes | 2 |
 * | 104 | 3 | male (1) | yes | 1 (on neither side) |
 */
final class PrivacyHospitalQueriesTest extends DatabaseKernelTestCase
{
    use InsertsProjectionRowsTrait;

    private const string SIDE_A = 'state_id = 1';
    private const string SIDE_B = 'state_id = 2';

    public function testTheBreakdownCountsTheCasesOfEveryCellPerHospital(): void
    {
        $breakdown = HospitalBreakdown::fetch(
            $this->connection(),
            ['all' => 'COUNT(*)', 'cpr' => 'COUNT(*) FILTER (WHERE is_cpr)', 'female' => 'COUNT(*) FILTER (WHERE gender_code = 2)'],
            'FROM allocation_stats_projection WHERE state_id IN (:states)',
            ['states' => [1, 2]],
            ['states' => \Doctrine\DBAL\ArrayParameterType::INTEGER],
        );

        ksort($breakdown['all']);
        ksort($breakdown['cpr']);
        self::assertSame(['all' => [101 => 2, 102 => 1, 103 => 2], 'cpr' => [101 => 1, 103 => 2], 'female' => [102 => 1]], $breakdown);
    }

    public function testTheBreakdownOfNoCellsQueriesNothing(): void
    {
        self::assertSame([], HospitalBreakdown::fetch($this->connection(), [], 'FROM no_such_table'));
    }

    public function testTheCoreCountsGiveTheHospitalsPerSide(): void
    {
        [$sideA, $sideB] = DualSideHospitals::core(
            $this->connection(),
            ['total' => 'TRUE', 'cpr' => 'is_cpr'],
            self::SIDE_A,
            self::SIDE_B,
            [],
            [],
        );

        self::assertSame(['total' => [101], 'cpr' => [101]], $sideA);
        self::assertSame(['total' => [102, 103], 'cpr' => [103]], $sideB);
    }

    public function testTheDistributionGivesTheHospitalsPerSideForEveryBucket(): void
    {
        $branches = array_intersect_key(DualSideHospitals::standardBranches(), ['gender' => true]);

        [$sideA, $sideB] = DualSideHospitals::distribution($this->connection(), $branches, self::SIDE_A, self::SIDE_B, [], []);

        ksort($sideA);
        ksort($sideB);
        self::assertSame(['gender.female' => [], 'gender.male' => [101]], $sideA);
        self::assertSame(['gender.female' => [102], 'gender.male' => [103]], $sideB);
    }

    /**
     * A row outside a branch's condition belongs to no cell (#2230: covered with fixed rows, no longer by chance).
     * Only the CPR rows count: hospital 101 on side A, 103 on side B; 102 has no CPR row and appears nowhere.
     */
    public function testARowOutsideTheConditionOfABranchBelongsToNoCell(): void
    {
        $branches = ['cpr_gender' => ['gender_code::text', 'is_cpr']];

        [$sideA, $sideB] = DualSideHospitals::distribution($this->connection(), $branches, self::SIDE_A, self::SIDE_B, [], []);

        self::assertSame(['cpr_gender.1' => [101]], $sideA);
        self::assertSame(['cpr_gender.1' => [103]], $sideB);
    }

    public function testASliceBranchCountsPerGroupWithOrWithoutTheHospitals(): void
    {
        $columns = ['gender' => 'gender_code'];

        $with = $this->slice(SliceBranchSql::sql('gender', $columns, ['gender::text'], true));
        $without = $this->slice(SliceBranchSql::sql('gender', $columns, ['gender::text'], false, 'is_cpr'));

        // Male: 2 cases at 101 and 2 at 103; with the CPR condition 1 at 101 and 2 at 103.
        self::assertSame([['gender', '1', 4, '101,103'], ['gender', '2', 1, '102']], $with);
        self::assertSame([['gender', '1', 3, null]], $without);
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->insertProjectionRow('2026-03-01 08:00:00', ['hospital_id' => 101, 'state_id' => 1, 'gender_code' => 1, 'is_cpr' => true]);
        $this->insertProjectionRow('2026-03-02 08:00:00', ['hospital_id' => 101, 'state_id' => 1, 'gender_code' => 1, 'is_cpr' => false]);
        $this->insertProjectionRow('2026-03-03 08:00:00', ['hospital_id' => 102, 'state_id' => 2, 'gender_code' => 2, 'is_cpr' => false]);
        $this->insertProjectionRow('2026-03-04 08:00:00', ['hospital_id' => 103, 'state_id' => 2, 'gender_code' => 1, 'is_cpr' => true]);
        $this->insertProjectionRow('2026-03-05 08:00:00', ['hospital_id' => 103, 'state_id' => 2, 'gender_code' => 1, 'is_cpr' => true]);
        $this->insertProjectionRow('2026-03-06 08:00:00', ['hospital_id' => 104, 'state_id' => 3, 'gender_code' => 1, 'is_cpr' => true]);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * Runs one branch over a slice of states 1 and 2; the hospitals come sorted for the comparison.
     *
     * @return list<array{string, string, int, ?string}>
     */
    private function slice(string $branch): array
    {
        $rows = $this->connection()->fetchAllAssociative(sprintf(
            "WITH slice AS (SELECT * FROM allocation_stats_projection WHERE state_id IN (1, 2))\n%s\nORDER BY dim1",
            $branch,
        ));

        return array_map(static function (array $row): array {
            $hospitals = null;
            if (null !== $row['hospitals']) {
                $ids = explode(',', (string) $row['hospitals']);
                sort($ids);
                $hospitals = implode(',', $ids);
            }

            return [(string) $row['slice_kind'], (string) $row['dim1'], (int) $row['count'], $hospitals];
        }, $rows);
    }
}
