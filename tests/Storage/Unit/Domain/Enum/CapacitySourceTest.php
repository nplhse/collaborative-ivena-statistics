<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Domain\Enum;

use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CapacitySourceTest extends TestCase
{
    /**
     * @return iterable<string, array{CapacitySource, string}>
     */
    public static function labelKeys(): iterable
    {
        yield 'filesystem' => [CapacitySource::Filesystem, 'storage.capacity_source.filesystem'];
        yield 'none' => [CapacitySource::None, 'storage.capacity_source.none'];
    }

    #[DataProvider('labelKeys')]
    public function testLabelKeyFollowsTheValue(CapacitySource $source, string $expected): void
    {
        $labelKey = $source->labelKey();

        self::assertSame($expected, $labelKey);
    }
}
