<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\CellSuppression;

use App\Statistics\Application\CellSuppression\CellSuppressionContext;
use App\Statistics\Application\CellSuppression\CellSuppressionReason;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * Context: viewer's own hospital 9, `cpr` from hospitals 1, 2 and 3, `resus` from hospital 1 only.
     *
     * @return iterable<string, array{string, int, ?CellSuppressionReason}>
     */
    public static function cells(): iterable
    {
        yield 'enough hospitals and cases' => ['cpr', 12, null];
        yield 'too few hospitals' => ['resus', 40, CellSuppressionReason::Hospitals];
        yield 'no hospitals known for the key' => ['shock', 40, CellSuppressionReason::Hospitals];
        yield 'too few cases' => ['cpr', 9, CellSuppressionReason::Cases];
    }

    #[DataProvider('cells')]
    public function testCellsAreJudgedByTheirHospitalsAndUnknownCellsFailClosed(string $key, int $cases, ?CellSuppressionReason $expected): void
    {
        $context = new CellSuppressionContext([9], ['cpr' => [1, 2, 3]])->with(['resus' => [1]]);

        $reason = $context->reason($key, $cases);

        self::assertSame($expected, $reason);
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
