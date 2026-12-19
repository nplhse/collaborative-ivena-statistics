<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Support;

use App\Allocation\Domain\Entity\Department;
use App\Allocation\Domain\Entity\DispatchArea;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\Speciality;
use App\Allocation\Domain\Entity\State;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Contract\ClosureRebuildRequestInterface;
use App\Statistics\Application\Contract\ClosureVolumeProjectionRebuildInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

use function Zenstruck\Foundry\Persistence\flush_after;

/**
 * One hospital with Tuesday allocations from March and five closures in April to June (ADR 015 phase 4), and the
 * helpers that add imports and compare the incremental closure rebuild with a full one.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait BuildsIncrementalClosureScenario
{
    /** @var array<string, mixed> */
    private static array $seed = [];

    /**
     * Runs the queued requests incrementally, then rebuilds the hospital in full and compares.
     *
     * @return int events the incremental run rebuilt
     */
    private static function assertIncrementalEqualsFull(): int
    {
        $rebuild = self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class);
        $rebuild->consume();
        $events = (int) self::connection()->fetchOne("SELECT metrics->>'events' FROM job_run WHERE job = 'closure_rebuild' ORDER BY started_at DESC, id DESC LIMIT 1");
        $incremental = self::rows();
        self::assertNotEmpty($incremental);

        $rebuild->rebuild(null, [self::hospitalId()]);

        self::assertSame(self::rows(), $incremental, 'The incremental rebuild must match a full rebuild.');

        return $events;
    }

    private static function build(string $allocationsUntil = '2026-07-01', string $closuresUntil = '2026-07-01'): void
    {
        self::seedHospital();
        self::allocationImport('2026-03-01', $allocationsUntil, self::tuesdayAllocations('2026-03-01', $allocationsUntil));
        foreach ([['2026-04-01', '2026-05-01'], ['2026-05-01', '2026-06-01'], ['2026-06-01', '2026-07-01']] as [$from, $to]) {
            if ($from < $closuresUntil) {
                self::closureImport($from, $to, self::closuresIn($from, $to));
            }
        }
        self::rebuildAll();
    }

    private static function rebuildAll(): void
    {
        self::connection()->executeStatement('DELETE FROM closure_rebuild_request');
        self::getContainer()->get(ClosureVolumeProjectionRebuildInterface::class)->rebuild(null, [self::hospitalId()]);
    }

    private static function seedHospital(): void
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatch = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatch, 'owner' => $user, 'createdBy' => $user]);
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne(['code' => random_int(700, 799)]);
        IndicationNormalizedFactory::createOne();
        self::$seed = [
            'user' => $user,
            'state' => $state,
            'dispatch' => $dispatch,
            'hospital' => $hospital,
            'speciality' => SpecialityFactory::createOne(['name' => 'Incremental Speciality']),
            'd1' => DepartmentFactory::createOne(['name' => 'Incremental D1']),
            'd2' => DepartmentFactory::createOne(['name' => 'Incremental D2']),
        ];
    }

    /**
     * Two allocations a day in D1 and one in D2; every fifth needs the shock room. Only the Tuesdays are kept:
     * every closure of the scenario falls on a Tuesday, its context ends by 02:00 the next day, and the reference
     * uses the same weekday, so the other days would not change a single row, at about seven times the cost.
     *
     * @return list<array{0: string, 1: string, 2?: bool}>
     */
    private static function tuesdayAllocations(string $from, string $to): array
    {
        $allocations = [];
        $index = 0;
        for ($day = new \DateTimeImmutable($from); $day < new \DateTimeImmutable($to); $day = $day->modify('+1 day')) {
            foreach ([['10:10:00', 'd1'], ['14:40:00', 'd1'], ['11:30:00', 'd2']] as [$time, $department]) {
                $resus = 0 === ++$index % 5;
                if ('2' === $day->format('N')) {
                    $allocations[] = [$day->format('Y-m-d').' '.$time, $department, $resus];
                }
            }
        }

        return $allocations;
    }

    /**
     * Closures of the test scenario that start inside [from, to).
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private static function closuresIn(string $from, string $to): array
    {
        $all = [
            ['2026-04-07 10:00:00', '2026-04-07 14:00:00', 'd1', 'emergency'],
            ['2026-04-21 08:00:00', '2026-04-21 20:00:00', 'd1', 'other'],
            ['2026-04-21 08:00:00', '2026-04-21 20:00:00', 'd2', 'inpatient'],
            ['2026-05-19 08:00:00', '2026-05-19 11:00:00', 'd2', 'emergency'],
            ['2026-06-02 06:00:00', '2026-06-02 09:00:00', 'd1', 'outpatient'],
        ];

        return array_values(array_filter($all, static fn (array $closure): bool => $closure[0] >= $from && $closure[0] < $to));
    }

    /**
     * Adds an allocation import with a derived export period and queues its volume request, like the import pipeline.
     *
     * @param list<array{0: string, 1: string, 2?: bool}> $allocations created_at, department key, requires resus
     */
    private static function allocationImport(string $from, string $to, array $allocations): int
    {
        $import = ImportFactory::createOne([
            'hospital' => self::$seed['hospital'],
            'createdBy' => self::$seed['user'],
            'type' => ImportType::ALLOCATION,
            'status' => ImportStatus::COMPLETED,
        ]);
        // One flush for all allocations instead of one per createOne() keeps this test fast.
        flush_after(static function () use ($import, $allocations): void {
            foreach ($allocations as $allocation) {
                AllocationFactory::createOne([
                    'import' => $import,
                    'hospital' => self::$seed['hospital'],
                    'state' => self::$seed['state'],
                    'dispatchArea' => self::$seed['dispatch'],
                    'speciality' => self::$seed['speciality'],
                    'department' => self::$seed[$allocation[1]],
                    'createdAt' => new \DateTimeImmutable($allocation[0]),
                    'arrivalAt' => new \DateTimeImmutable($allocation[0])->modify('+20 minutes'),
                    'urgency' => AllocationUrgency::EMERGENCY,
                    'requiresResus' => $allocation[2] ?? false,
                    'requiresCathlab' => false,
                ]);
            }
        });
        $importId = (int) $import->getId();
        self::derivePeriod($importId, $from, $to);
        self::rebuildProjection($importId);
        self::requests()->requestVolume(self::hospitalId(), new \DateTimeImmutable($from), new \DateTimeImmutable($to));

        return $importId;
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $closures start, end, department key, care level
     */
    private static function closureImport(string $from, string $to, array $closures): void
    {
        $import = ImportFactory::createOne([
            'hospital' => self::$seed['hospital'],
            'createdBy' => self::$seed['user'],
            'type' => ImportType::CLOSURE,
            'status' => ImportStatus::COMPLETED,
        ]);
        $importId = (int) $import->getId();
        foreach ($closures as [$start, $end, $department, $careLevel]) {
            self::connection()->insert('closure_interval', [
                'hospital_id' => self::hospitalId(),
                'import_id' => $importId,
                'speciality_id' => (int) self::$seed['speciality']->getId(),
                'department_id' => (int) self::$seed[$department]->getId(),
                'starts_at' => $start,
                'ends_at' => $end,
                'care_level' => $careLevel,
                'reason' => 'no_bed_capacity',
                'facility_kind' => 'clinic',
                'closure_unit' => 'unit '.$department,
                'source_group_id' => null,
                'source_recorded_at' => $start,
                'source_changed_at' => $start,
            ]);
        }
        self::derivePeriod($importId, $from, $to);
        self::requests()->requestAnalysis(self::hospitalId(), new \DateTimeImmutable($from), new \DateTimeImmutable($to));
    }

    private static function derivePeriod(int $importId, string $from, string $to): void
    {
        self::connection()->executeStatement(
            "UPDATE import SET export_starts_at = ?, export_ends_at = ?, export_period_source = 'derived' WHERE id = ?",
            [$from.' 00:00:00', $to.' 00:00:00', $importId],
        );
    }

    private static function rebuildProjection(int $importId): void
    {
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport($importId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function rows(): array
    {
        return self::connection()->fetchAllAssociative(
            <<<'SQL'
SELECT event_id, scope, speciality_id, department_id, metric_kind, bucket_start, bucket_end, in_closure,
       observed_area, expected_area, observed_hospital, expected_hospital, evaluable_seconds, bucket_seconds,
       reference_slot_count, blocked_slot_count, reference_assignment_count, reference_mode, influenced, quality,
       closure_relevance, closed_department_count, provisional, provisional_reason, reference_cutoff
FROM closure_volume_hour
ORDER BY event_id, scope, speciality_id, department_id, metric_kind, bucket_start
SQL,
        );
    }

    private static function requests(): ClosureRebuildRequestInterface
    {
        return self::getContainer()->get(ClosureRebuildRequestInterface::class);
    }

    private static function hospitalId(): int
    {
        return (int) self::$seed['hospital']->getId();
    }

    private static function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    /**
     * Loads the seed entities again in the entity manager of the current kernel; the shared ones were created by
     * the kernel of setUpBeforeClass().
     */
    private static function reloadSeed(): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $classes = [
            'user' => User::class,
            'state' => State::class,
            'dispatch' => DispatchArea::class,
            'hospital' => Hospital::class,
            'speciality' => Speciality::class,
            'd1' => Department::class,
            'd2' => Department::class,
        ];
        foreach ($classes as $key => $class) {
            $entity = $entityManager->find($class, self::$seed[$key]->getId());
            self::assertNotNull($entity);
            self::$seed[$key] = $entity;
        }
    }
}
