<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Tests\Statistics\Support\BuildsIncrementalClosureScenario;
use App\Tests\Support\Foundry\CreatesDataForTheClass;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * ADR 015 phase 4: after every change, the incremental rebuild must leave exactly the rows a full
 * rebuild of the hospital produces, while rebuilding only the events the change can reach. The complete scenario is
 * built once for the class (#2201).
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class ClosureVolumeIncrementalRebuildTest extends KernelTestCase
{
    use BuildsIncrementalClosureScenario;
    use CreatesDataForTheClass;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::createDataForTheClass(static function (): void {
            self::build();
        });
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::reloadSeed();
    }

    #[Test]
    public function allocationsBeforeEveryReferenceRebuildOnlyTheProvisionalEvents(): void
    {
        self::allocationImport('2026-02-02', '2026-02-09', [['2026-02-03 10:10:00', 'd1']]);

        $events = self::assertIncrementalEqualsFull();

        self::assertSame(0, $events, 'No event can see February and none is provisional.');
    }

    #[Test]
    public function allocationsInsideTheReferenceRebuildTheEventsThatSeeThem(): void
    {
        // All scenario closures fall on Tuesdays; the reference compares the same weekday.
        self::allocationImport('2026-04-28', '2026-04-29', [['2026-04-28 10:20:00', 'd1'], ['2026-04-28 11:40:00', 'd2']]);

        $events = self::assertIncrementalEqualsFull();

        self::assertSame(3, $events, 'The events of 7 April, 21 April and 19 May reach 28 April; 2 June does not.');
    }

    #[Test]
    public function correctedAndDeletedAllocationsAreRebuilt(): void
    {
        $import = self::allocationImport('2026-04-14', '2026-04-15', [['2026-04-14 10:20:00', 'd1'], ['2026-04-14 11:40:00', 'd2']]);
        self::assertIncrementalEqualsFull();

        self::connection()->executeStatement('UPDATE allocation SET requires_resus = TRUE WHERE import_id = ?', [$import]);
        self::rebuildProjection($import);
        self::requests()->requestVolume(self::hospitalId(), new \DateTimeImmutable('2026-04-14'), new \DateTimeImmutable('2026-04-15'));
        self::assertIncrementalEqualsFull();

        self::connection()->executeStatement('DELETE FROM allocation_stats_projection WHERE import_id = ?', [$import]);
        self::connection()->executeStatement('DELETE FROM allocation WHERE import_id = ?', [$import]);
        self::requests()->requestVolume(self::hospitalId(), new \DateTimeImmutable('2026-04-14'), new \DateTimeImmutable('2026-04-15'));
        self::assertIncrementalEqualsFull();
    }

    #[Test]
    public function changedAndRemovedClosuresRebuildTheirNeighbours(): void
    {
        self::connection()->executeStatement(
            "UPDATE closure_interval SET care_level = 'other' WHERE starts_at = '2026-04-07 10:00:00'",
        );
        self::requests()->requestAnalysis(self::hospitalId(), new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-05-01'));
        self::assertIncrementalEqualsFull();

        self::connection()->executeStatement("DELETE FROM closure_interval WHERE starts_at = '2026-05-19 08:00:00'");
        self::requests()->requestAnalysis(self::hospitalId(), new \DateTimeImmutable('2026-05-01'), new \DateTimeImmutable('2026-06-01'));
        self::assertIncrementalEqualsFull();
        self::assertSame(3, (int) self::connection()->fetchOne('SELECT COUNT(DISTINCT event_id) FROM closure_volume_hour'));
    }

    #[Test]
    public function changedGroupingReplacesTheEvent(): void
    {
        $before = self::connection()->fetchFirstColumn('SELECT DISTINCT event_id FROM closure_volume_hour ORDER BY 1');
        // The two simultaneous closures of 21 April form a cluster; a shared IVENA group id turns them into a group event.
        self::connection()->executeStatement(
            "UPDATE closure_interval SET source_group_id = '4711' WHERE starts_at = '2026-04-21 08:00:00'",
        );
        self::requests()->requestAnalysis(self::hospitalId(), new \DateTimeImmutable('2026-04-01'), new \DateTimeImmutable('2026-05-01'));

        self::assertIncrementalEqualsFull();

        $after = self::connection()->fetchFirstColumn('SELECT DISTINCT event_id FROM closure_volume_hour ORDER BY 1');
        self::assertNotSame($before, $after, 'The cluster event is gone and the group event has rows.');
        self::assertCount(4, $after);
    }

    #[Test]
    public function aNoOpImportRebuildsWithoutChangingAnything(): void
    {
        $before = self::rows();
        self::requests()->requestVolume(self::hospitalId(), new \DateTimeImmutable('2026-06-15'), new \DateTimeImmutable('2026-06-16'));

        self::assertIncrementalEqualsFull();

        self::assertSame($before, self::rows());
    }
}
