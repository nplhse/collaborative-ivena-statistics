<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use PHPUnit\Framework\TestCase;

/**
 * Hospitals 1–3 are foreign, 9 is the viewer's own.
 */
final class CellSuppressionContextTest extends TestCase
{
    public function testAnInactiveContextHidesNothing(): void
    {
        $context = CellSuppressionContext::none();

        self::assertSame([false, null, []], [$context->isActive(), $context->reason('cpr', 2), $context->partition(['a' => 2])]);
    }

    public function testCellsAreJudgedByTheirHospitalsAndUnknownCellsFailClosed(): void
    {
        $context = new CellSuppressionContext([9], ['cpr' => [1, 2, 3]])->with(['resus' => [1]]);

        self::assertSame(
            [null, CellSuppressionReason::Hospitals, CellSuppressionReason::Hospitals, CellSuppressionReason::Cases],
            [
                $context->reason('cpr', 12),
                $context->reason('resus', 40),
                // No hospitals known for this key.
                $context->reason('shock', 40),
                $context->reason('cpr', 9),
            ],
        );
    }

    public function testPartitionsAddTheComplement(): void
    {
        $context = new CellSuppressionContext([9], ['gender.M' => [1, 2, 3], 'gender.F' => [1, 2, 3], 'gender.X' => [1, 2, 3]]);

        // 50 + 20 + 3 = 73: the 3 is too small, the 20 is hidden as well.
        self::assertSame(
            ['gender.X' => CellSuppressionReason::Cases, 'gender.F' => CellSuppressionReason::Complementary],
            $context->partition(['gender.M' => 50, 'gender.F' => 20, 'gender.X' => 3]),
        );
    }
}
