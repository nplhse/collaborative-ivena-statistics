<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Domain\Enum;

use App\Storage\Domain\Enum\StorageLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StorageLocationTest extends TestCase
{
    /**
     * @return iterable<string, array{StorageLocation, string}>
     */
    public static function labelKeys(): iterable
    {
        yield 'previous release' => [StorageLocation::PreviousRelease, 'storage.location.previous_release'];
        yield 'deploy root' => [StorageLocation::DeployRoot, 'storage.location.deploy_root'];
    }

    #[DataProvider('labelKeys')]
    public function testLabelKeyFollowsTheValue(StorageLocation $location, string $expected): void
    {
        $labelKey = $location->labelKey();

        self::assertSame($expected, $labelKey);
    }
}
