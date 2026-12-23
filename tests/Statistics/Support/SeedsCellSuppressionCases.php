<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Statistics\RefreshesStatisticsFunctionalDataTrait;
use App\User\Domain\Factory\UserFactory;

/**
 * Small cells of a cross-hospital top list (#1858). Three foreign hospitals A, B, C in March 2026:
 *   CellBig:   A 5, B 5, C 5 = 15 cases, 3 hospitals → shown
 *   CellFew:   A 1, B 1, C 1 =  3 cases, 3 hospitals → "< 10"
 *   CellAlone: A 4            =  4 cases, 1 hospital  → "< 3 hospitals"
 * The whole result passes the comparison rule (A 10, B 6, C 6 cases). The top list shows every value, so CellAlone
 * and CellFew together are the total minus CellBig: 7 cases, too few, so CellBig is hidden as well (#2517). Only the four CellAlone cases of A are CPR
 * cases, so the CPR cell of the overview and the insights dashboard has one hospital. The CellFew cases have their
 * own indication (3 cases, 3 hospitals); the other 19 cases share one. CellBig and CellAlone (19 cases, A 9, B 5,
 * C 5) are assignments to a closed department.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait SeedsCellSuppressionCases
{
    use RefreshesStatisticsFunctionalDataTrait;

    /**
     * @param bool $fewArrivesEarly the 3 CellFew cases take 5 minutes instead of 20, so they form their own bucket
     *
     * @return array{indicationId: int, fewIndicationId: int} the two normalized indications
     */
    private static function seedCellSuppressionCases(bool $fewArrivesEarly = false): array
    {
        $user = UserFactory::createOne(['username' => 'cell-suppression-'.bin2hex(random_bytes(4))]);
        $state = StateFactory::createOne(['name' => 'CellSuppressionState']);
        $dispatchArea = DispatchAreaFactory::createOne(['name' => 'CellSuppressionDispatch', 'state' => $state]);
        SpecialityFactory::createOne(['name' => 'CellSuppressionSpec']);
        AssignmentFactory::createOne(['name' => 'CellSuppressionAssign']);
        IndicationRawFactory::createOne(['name' => 'CellSuppressionRaw']);
        $indication = IndicationNormalizedFactory::createOne(['name' => 'CellSuppressionNorm']);
        $fewIndication = IndicationNormalizedFactory::createOne(['name' => 'CellSuppressionFewNorm']);
        $big = DepartmentFactory::createOne(['name' => 'CellBig']);
        $few = DepartmentFactory::createOne(['name' => 'CellFew']);
        $alone = DepartmentFactory::createOne(['name' => 'CellAlone']);

        $cases = [
            'A' => [[$big, 5], [$few, 1], [$alone, 4]],
            'B' => [[$big, 5], [$few, 1]],
            'C' => [[$big, 5], [$few, 1]],
        ];

        $importIds = [];
        foreach ($cases as $name => $departments) {
            $hospital = HospitalFactory::createOne([
                'name' => 'CellSuppressionHospital'.$name,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'tier' => HospitalTier::FULL,
                'location' => HospitalLocation::URBAN,
                // Not the signed-in viewer's hospitals.
                'owner' => $user,
                'createdBy' => $user,
            ]);
            $import = ImportFactory::createOne([
                'name' => 'CellSuppressionImport'.$name,
                'hospital' => $hospital,
                'createdBy' => $user,
                // Without a finished import the time series has no data for the month, instead of a hidden value.
                'status' => ImportStatus::COMPLETED,
            ]);
            $importIds[] = (int) $import->getId();

            $day = 1;
            foreach ($departments as [$department, $count]) {
                for ($i = 0; $i < $count; ++$i, ++$day) {
                    $createdAt = new \DateTimeImmutable(sprintf('2026-03-%02d 10:00:00', $day));
                    AllocationFactory::createOne([
                        'import' => $import,
                        'hospital' => $hospital,
                        'state' => $state,
                        'dispatchArea' => $dispatchArea,
                        'department' => $department,
                        'isCPR' => $department === $alone,
                        'departmentWasClosed' => $department !== $few,
                        'indicationNormalized' => $department === $few ? $fewIndication : $indication,
                        'createdAt' => $createdAt,
                        'arrivalAt' => $createdAt->modify($fewArrivesEarly && $department === $few ? '+5 minutes' : '+20 minutes'),
                    ]);
                }
            }
        }

        self::rebuildProjectionForImports($importIds);
        self::refreshOverviewMaterializedViews();

        return ['indicationId' => (int) $indication->getId(), 'fewIndicationId' => (int) $fewIndication->getId()];
    }
}
