<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application\IndicationDashboard\DTO;

use App\Statistics\Application\IndicationDashboard\DTO\IndicationDistributionRow;
use PHPUnit\Framework\TestCase;

final class IndicationDistributionRowTest extends TestCase
{
    public function testShownCasesAddsUpTheRows(): void
    {
        self::assertSame(42, IndicationDistributionRow::shownCases([
            new IndicationDistributionRow('ground', 40, 80.0),
            new IndicationDistributionRow('air', 2, 4.0),
        ]));
    }

    public function testShownCasesIsLeftOutNextToAHiddenRow(): void
    {
        self::assertNull(IndicationDistributionRow::shownCases([
            new IndicationDistributionRow('ground', 40, 80.0),
            new IndicationDistributionRow('air', 0, 0.0, '< 10'),
        ]));
    }
}
