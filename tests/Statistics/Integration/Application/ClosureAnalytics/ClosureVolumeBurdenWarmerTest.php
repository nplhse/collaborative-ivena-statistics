<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Application\ClosureAnalytics;

use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\Statistics\ClosureAnalytics\Application\Volume\ClosureVolumeBurdenWarmer;
use App\Tests\Statistics\Support\SeedsBurdenWarmingFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Which default overviews of the volume burden the warmer fills (#1012); the cache hits of the pages are checked over
 * HTTP in ClosureVolumeBurdenWarmingTest.
 */
#[ResetDatabase]
final class ClosureVolumeBurdenWarmerTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use SeedsBurdenWarmingFixture;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->seedWarmingFixture();
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild();
    }

    public function testWarmsOneEntryPerHospitalOfSingleHospitalUsers(): void
    {
        $warmed = $this->warmer()->warm(null);

        // Each user sees one hospital, so their default overview, "my hospitals" and the hospital scope end in the same
        // canonical scope; owner and grantee of the north share it: one entry for the north, one for the south.
        self::assertSame(2, $warmed);
    }

    public function testWarmsAtMostTheLimit(): void
    {
        $warmed = $this->warmer()->warm(null, limit: 1);

        self::assertSame(1, $warmed);
    }

    public function testStopsWhileAClosureRebuildIsPending(): void
    {
        // Written directly: requestVolume() would run the rebuild at once (its message is synchronous in tests).
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO closure_rebuild_request (kind, hospital_id, requested_at) VALUES ('volume', :hospital, :now)",
            ['hospital' => $this->northId, 'now' => self::NOW],
        );

        $warmed = $this->warmer()->warm(null);

        self::assertSame(0, $warmed);
    }

    public function testSkipsAHospitalThatNoLongerExists(): void
    {
        $warmed = $this->warmer()->warm([$this->southId + 1000]);

        self::assertSame(0, $warmed);
    }

    private function warmer(): ClosureVolumeBurdenWarmer
    {
        return self::getContainer()->get(ClosureVolumeBurdenWarmer::class);
    }
}
