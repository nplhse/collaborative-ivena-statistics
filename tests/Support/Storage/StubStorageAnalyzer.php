<?php

declare(strict_types=1);

namespace App\Tests\Support\Storage;

use App\Storage\Application\Capacity\BudgetCapacityProvider;
use App\Storage\Application\Capacity\CapacityResolver;
use App\Storage\Application\Capacity\FilesystemCapacityProvider;
use App\Storage\Application\Capacity\FilesystemSpace;
use App\Storage\Application\Contract\DatabaseSizeReaderInterface;
use App\Storage\Application\Contract\FileStorageScannerInterface;
use App\Storage\Application\Contract\FilesystemSpaceReaderInterface;
use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Layout\StorageLayout;
use App\Storage\Application\Measurement\StorageAnalyzer;
use App\Storage\Application\Scan\FileScan;
use App\Storage\Application\StorageSettings;
use App\Storage\Domain\Enum\StorageCategory;
use App\Storage\Domain\Enum\StorageLocation;
use App\Storage\Domain\ValueObject\StorageMeasurementItem;
use App\Tests\Support\DateTime\ClockDurationClock;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * A real StorageAnalyzer on stubbed readers, for the code that uses its result (StorageAnalyzerTest covers the
 * analyzer itself).
 *
 * The standalone root /app holds vendor (2500 bytes, application) and var_imports (500 bytes, imports); the database
 * has 1000 bytes. That makes 4000 of a 5000-byte budget (notice) on a filesystem with 30000 of 100000 bytes free,
 * measured at 2026-10-25 23:30 UTC, which is 2026-10-26 in Berlin.
 */
final class StubStorageAnalyzer
{
    public const string ROOT = '/app';

    public const string MEASURED_ON = '2026-10-26';

    /**
     * @param bool $databaseFails the database size cannot be read, so there is no total
     * @param bool $scanFails     the file scan throws, as an unexpected error would
     * @param bool $filesystem    false when the filesystem space cannot be read
     */
    public static function create(bool $databaseFails = false, bool $scanFails = false, bool $filesystem = true): StorageAnalyzer
    {
        $settings = new StorageSettings(80, 90, 99, 5000, 'budget', 36);
        $clock = new MockClock(new \DateTimeImmutable('2026-10-25 23:30:00', new \DateTimeZone('UTC')));

        return new StorageAnalyzer(
            new class implements StorageLayoutDetectorInterface {
                #[\Override]
                public function detect(): StorageLayout
                {
                    return StorageLayout::standalone(StubStorageAnalyzer::ROOT);
                }
            },
            new readonly class($scanFails) implements FileStorageScannerInterface {
                public function __construct(private bool $fails)
                {
                }

                #[\Override]
                public function scan(StorageLayout $layout): FileScan
                {
                    if ($this->fails) {
                        throw new \RuntimeException('disk gone');
                    }

                    return new FileScan(
                        [
                            new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Application, 'vendor', 2500),
                            new StorageMeasurementItem(StorageLocation::Project, StorageCategory::Imports, 'var_imports', 500),
                        ],
                        12,
                        [],
                        true,
                    );
                }
            },
            new readonly class($databaseFails) implements DatabaseSizeReaderInterface {
                public function __construct(private bool $fails)
                {
                }

                #[\Override]
                public function bytes(): int
                {
                    if ($this->fails) {
                        throw new \RuntimeException('connection refused');
                    }

                    return 1000;
                }
            },
            new readonly class($filesystem) implements FilesystemSpaceReaderInterface {
                public function __construct(private bool $available)
                {
                }

                #[\Override]
                public function read(string $path): ?FilesystemSpace
                {
                    return $this->available ? new FilesystemSpace(100_000, 30_000) : null;
                }
            },
            new CapacityResolver($settings, [new BudgetCapacityProvider($settings), new FilesystemCapacityProvider()]),
            $settings,
            $clock,
            new ClockDurationClock($clock),
            new NullLogger(),
        );
    }
}
