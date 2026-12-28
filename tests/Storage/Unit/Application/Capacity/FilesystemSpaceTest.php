<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Capacity;

use App\Storage\Application\Capacity\FilesystemSpace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FilesystemSpaceTest extends TestCase
{
    public function testUsedIsTotalMinusFree(): void
    {
        $space = new FilesystemSpace(100, 40);

        $used = $space->usedBytes();

        self::assertSame(60, $used);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function implausibleSpaces(): iterable
    {
        yield 'no total' => [0, 0];
        yield 'negative free space' => [100, -1];
        yield 'more free than total' => [100, 101];
    }

    #[DataProvider('implausibleSpaces')]
    public function testRejectsImplausibleValues(int $total, int $free): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('Implausible filesystem space: %d free of %d.', $free, $total));

        new FilesystemSpace($total, $free);
    }
}
