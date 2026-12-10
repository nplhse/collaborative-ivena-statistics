<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText;

use App\Allocation\Application\FreeText\SmallCellPolicy;
use PHPUnit\Framework\TestCase;

final class SmallCellPolicyTest extends TestCase
{
    public function testSuppressesOneToNineByDefaultAndKeepsZero(): void
    {
        $policy = new SmallCellPolicy();

        self::assertSame(0, $policy->value(0));
        self::assertNull($policy->value(1));
        self::assertNull($policy->value(9));
        self::assertSame(10, $policy->value(10));
        self::assertSame('< 10', $policy->label());
    }

    public function testThresholdOneShowsEveryCount(): void
    {
        $policy = new SmallCellPolicy(1);

        self::assertSame(1, $policy->value(1));
        self::assertFalse($policy->isSuppressed(1));
    }

    public function testRejectsThresholdBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SmallCellPolicy(0);
    }
}
