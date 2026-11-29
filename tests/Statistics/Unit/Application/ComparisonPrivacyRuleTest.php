<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Statistics\Application\ComparisonPrivacyRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonPrivacyRuleTest extends TestCase
{
    /**
     * Hospitals 1 and 2 are the viewer's own in every case; 10, 20, 30 are foreign.
     *
     * @return iterable<string, array{array<int, int>, bool}>
     */
    public static function results(): iterable
    {
        yield 'only own hospitals, no minimum' => [[1 => 5], true];
        yield 'two own hospitals only' => [[1 => 5, 2 => 7], true];
        yield 'no cases at all' => [[], true];
        yield 'three foreign hospitals, even split' => [[10 => 10, 20 => 10, 30 => 10], true];
        yield 'two foreign hospitals only' => [[10 => 10, 20 => 10], false];
        yield 'own plus one foreign: subtraction reveals it' => [[1 => 50, 2 => 50, 10 => 1], false];
        yield 'own plus two foreign, balanced' => [[1 => 100, 10 => 50, 20 => 50], true];
        yield 'hospitals without cases do not contribute' => [[10 => 10, 20 => 10, 30 => 0], false];
        // Foreign cases 85 + 15 = 100: the largest holds exactly 85 %.
        yield 'largest foreign at exactly 85 %' => [[1 => 999, 10 => 85, 20 => 15], true];
        // Foreign cases 851 + 149 = 1000: the largest holds 85.1 %.
        yield 'largest foreign at 85.1 %' => [[1 => 999, 10 => 851, 20 => 149], false];
        // Own hospital dominates the total; the foreign split 60 / 40 is what counts.
        yield 'own hospital is not part of the dominance check' => [[1 => 9000, 10 => 60, 20 => 40], true];
        yield 'three foreign, one dominates with 90 %' => [[10 => 90, 20 => 5, 30 => 5], false];
    }

    /** @param array<int, int> $casesByHospital */
    #[DataProvider('results')]
    public function testDecidesWhetherTheResultIsShown(array $casesByHospital, bool $expected): void
    {
        self::assertSame($expected, ComparisonPrivacyRule::isShown($casesByHospital, [1, 2]));
    }
}
