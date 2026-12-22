<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\AnalysisExplorer\Application\DTO;

use App\Statistics\AnalysisExplorer\Application\DTO\ExplorerDataBasis;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExplorerDataBasisTest extends TestCase
{
    #[DataProvider('shares')]
    public function testRoundingNeverHidesThatCasesAreIncludedOrLeftOut(int $included, int $total, float $percent, string $bound): void
    {
        $basis = new ExplorerDataBasis($included, $total);

        self::assertSame($percent, $basis->sharePercent());
        self::assertSame($bound, $basis->shareBound());
    }

    /**
     * @return iterable<string, array{int, int, float, string}>
     */
    public static function shares(): iterable
    {
        yield 'two thirds' => [80, 120, 66.7, 'exact'];
        yield 'none' => [0, 120, 0.0, 'exact'];
        yield 'all' => [120, 120, 100.0, 'exact'];
        yield 'one of 10,000' => [1, 10000, 0.1, 'below'];
        yield 'all but one of 10,000' => [9999, 10000, 99.9, 'above'];
        yield 'exactly 99.9' => [999, 1000, 99.9, 'exact'];
    }
}
