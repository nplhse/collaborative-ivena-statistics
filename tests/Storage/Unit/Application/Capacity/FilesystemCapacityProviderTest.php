<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Capacity;

use App\Storage\Application\Capacity\CapacityReference;
use App\Storage\Application\Capacity\FilesystemCapacityProvider;
use App\Storage\Application\Capacity\FilesystemSpace;
use App\Storage\Domain\Enum\CapacitySource;
use PHPUnit\Framework\TestCase;

final class FilesystemCapacityProviderTest extends TestCase
{
    public function testNamesTheFilesystemAsItsSource(): void
    {
        $provider = new FilesystemCapacityProvider();

        $source = $provider->source();

        self::assertSame(CapacitySource::Filesystem, $source);
    }

    public function testComparesTheFilesystemSizeWithTheFilesystemWideUsage(): void
    {
        $provider = new FilesystemCapacityProvider();

        $reference = $provider->provide(4000, new FilesystemSpace(100_000, 1000));

        // 100 000 total - 1000 free = 99 000 used; the measured 4000 of the application do not count.
        self::assertEquals(new CapacityReference(CapacitySource::Filesystem, 100_000, 99_000), $reference);
    }

    public function testHasNoReferenceWithoutTheFilesystemSpace(): void
    {
        $provider = new FilesystemCapacityProvider();

        $reference = $provider->provide(4000, null);

        self::assertNull($reference);
    }
}
