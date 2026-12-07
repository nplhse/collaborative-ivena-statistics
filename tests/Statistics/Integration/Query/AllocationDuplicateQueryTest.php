<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssessmentFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Statistics\Application\Contract\AllocationStatsProjectionRebuildInterface;
use App\Statistics\Application\Projection\DeduplicationStrategy;
use App\Statistics\Infrastructure\Query\AllocationDuplicateQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Each fixture holds a few allocations of the same case event (same created_at, arrival, age, …) unless a test
 * changes the event on purpose. "Duplicate" means: the row the deduplication would delete.
 */
#[ResetDatabase]
final class AllocationDuplicateQueryTest extends KernelTestCase
{
    use Factories;

    private const string EVENT_AT = '2025-03-01 08:00:00';

    private AllocationDuplicateQuery $query;

    /** @var array<string, object> */
    private array $reference;

    private object $hospital;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(AllocationDuplicateQuery::class);
        $this->reference = $this->seedReference();
        $this->hospital = $this->newHospital();
    }

    public function testEnrDuplicateOfAnOlderImportIsTheRowOfTheOlderImport(): void
    {
        $older = $this->import('2024-01-01 10:00:00');
        $newer = $this->import('2025-06-01 10:00:00');
        $olderRow = $this->allocation($older, caseIdHash: 'enr-1');
        $this->allocation($newer, caseIdHash: 'enr-1');

        self::assertSame(1, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, null));
        self::assertSame(1, $this->query->countDuplicateGroups(DeduplicationStrategy::Enr, null));
        self::assertSame([$olderRow], $this->query->duplicateAllocationIds(null));
        self::assertSame(0, $this->query->countDuplicateRows(DeduplicationStrategy::Fingerprint, null));
    }

    public function testSameEnrWithAnotherEventIsNoDuplicate(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $this->allocation($import, caseIdHash: 'enr-1');
        $this->allocation($import, caseIdHash: 'enr-1', eventAt: '2025-03-02 08:00:00');

        self::assertSame(0, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, null));
        self::assertSame([], $this->query->duplicateAllocationIds(null));
    }

    public function testRowsWithoutEnrAreDuplicatesByTheirFingerprint(): void
    {
        $older = $this->import('2024-01-01 10:00:00');
        $newer = $this->import('2025-06-01 10:00:00');
        $olderRow = $this->allocation($older);
        $this->allocation($newer);
        $this->allocation($newer, caseIdHash: 'enr-1');

        self::assertSame(1, $this->query->countDuplicateRows(DeduplicationStrategy::Fingerprint, null));
        self::assertSame(1, $this->query->countDuplicateGroups(DeduplicationStrategy::Fingerprint, null));
        self::assertSame(0, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, null));
        self::assertSame([$olderRow], $this->query->duplicateAllocationIds(null));
    }

    public function testWithinOneImportTheMoreCompleteRowIsKept(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $bare = $this->allocation($import, caseIdHash: 'enr-1');
        $this->allocation($import, caseIdHash: 'enr-1', notes: 'Note', withOccasion: true);

        self::assertSame([$bare], $this->query->duplicateAllocationIds(null));
    }

    public function testBetweenEquallyCompleteRowsOfOneImportTheLowestIdIsKept(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $first = $this->allocation($import, caseIdHash: 'enr-1');
        $second = $this->allocation($import, caseIdHash: 'enr-1');
        $third = $this->allocation($import, caseIdHash: 'enr-1');

        self::assertLessThan($second, $first);
        self::assertSame([$second, $third], $this->query->duplicateAllocationIds(null));
        self::assertSame(2, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, null));
        self::assertSame(1, $this->query->countDuplicateGroups(DeduplicationStrategy::Enr, null));
    }

    public function testTheNewerImportWinsOverAMoreCompleteRow(): void
    {
        $older = $this->import('2024-01-01 10:00:00');
        $newer = $this->import('2025-06-01 10:00:00');
        $complete = $this->allocation($older, caseIdHash: 'enr-1', notes: 'Note', withOccasion: true);
        $this->allocation($newer, caseIdHash: 'enr-1');

        self::assertSame([$complete], $this->query->duplicateAllocationIds(null));
    }

    public function testAHospitalIdLimitsTheDuplicatesToThatHospital(): void
    {
        $otherHospital = $this->newHospital();
        $import = $this->import('2025-06-01 10:00:00');
        $otherImport = $this->import('2025-06-01 10:00:00', $otherHospital);
        $this->allocation($import, caseIdHash: 'enr-1');
        $duplicate = $this->allocation($import, caseIdHash: 'enr-1');
        $this->allocation($otherImport, caseIdHash: 'enr-1');
        $this->allocation($otherImport, caseIdHash: 'enr-1');

        $hospitalId = (int) $this->hospital->getId();

        self::assertSame([$duplicate], $this->query->duplicateAllocationIds($hospitalId));
        self::assertSame(1, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, $hospitalId));
        self::assertSame(1, $this->query->countDuplicateGroups(DeduplicationStrategy::Enr, $hospitalId));
        self::assertSame(2, $this->query->countDuplicateRows(DeduplicationStrategy::Enr, null));
    }

    public function testTheSampleIsTheLowestDuplicateIdsUpToTheLimit(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $this->allocation($import, caseIdHash: 'enr-1');
        $second = $this->allocation($import, caseIdHash: 'enr-1');
        $third = $this->allocation($import, caseIdHash: 'enr-1');
        $this->allocation($import, caseIdHash: 'enr-1');

        self::assertSame([$second, $third], $this->query->sampleDuplicateIds(DeduplicationStrategy::Enr, null, 2));
    }

    public function testEnrGroupsSpanningSeveralYearsAreCountedButAreNoDuplicates(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $this->allocation($import, caseIdHash: 'enr-1', eventAt: '2024-03-01 08:00:00');
        $this->allocation($import, caseIdHash: 'enr-1', eventAt: '2025-03-01 08:00:00');
        $this->allocation($import, caseIdHash: 'enr-2', eventAt: '2025-03-01 08:00:00');
        $this->allocation($import, caseIdHash: 'enr-2', eventAt: '2025-04-01 08:00:00');

        self::assertSame(1, $this->query->countEnrHashGroupsSpanningMultipleYears(null));
        self::assertSame(1, $this->query->countEnrHashGroupsSpanningMultipleYears((int) $this->hospital->getId()));
        self::assertSame(0, $this->query->countEnrHashGroupsSpanningMultipleYears((int) $this->newHospital()->getId()));
        self::assertSame([], $this->query->duplicateAllocationIds(null));
    }

    public function testAssessmentIdsOfAllocationsSkipRowsWithoutAssessment(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $firstAssessment = AssessmentFactory::createOne();
        $secondAssessment = AssessmentFactory::createOne();
        $first = $this->allocation($import, assessment: $firstAssessment);
        $second = $this->allocation($import, eventAt: '2025-03-02 08:00:00', assessment: $secondAssessment);
        $without = $this->allocation($import, eventAt: '2025-03-03 08:00:00');
        $this->allocation($import, eventAt: '2025-03-04 08:00:00', assessment: AssessmentFactory::createOne());

        $ids = $this->query->assessmentIdsOfAllocations([$first, $second, $without]);
        sort($ids);

        self::assertSame([(int) $firstAssessment->getId(), (int) $secondAssessment->getId()], $ids);
        self::assertSame([], $this->query->assessmentIdsOfAllocations([]));
    }

    public function testCountAllocationsOfImportCountsOnlyTheGivenIdsOfThatImport(): void
    {
        $import = $this->import('2025-06-01 10:00:00');
        $other = $this->import('2025-06-01 10:00:00');
        $a = $this->allocation($import);
        $b = $this->allocation($import, eventAt: '2025-03-02 08:00:00');
        $this->allocation($import, eventAt: '2025-03-03 08:00:00');
        $c = $this->allocation($other, eventAt: '2025-03-04 08:00:00');

        self::assertSame(2, $this->query->countAllocationsOfImport([$a, $b, $c], (int) $import->getId()));
    }

    public function testOrphanProjectionRowsAreProjectionRowsWithoutAllocation(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $import = $this->import('2025-06-01 10:00:00');
        $this->allocation($import);
        $this->allocation($import, eventAt: '2025-03-02 08:00:00');
        $orphan = $this->allocation($import, eventAt: '2025-03-03 08:00:00');
        self::getContainer()->get(AllocationStatsProjectionRebuildInterface::class)->rebuildForImport((int) $import->getId());
        $connection->executeStatement('DELETE FROM allocation WHERE id = ?', [$orphan]);

        self::assertSame(1, $this->query->countOrphanProjections());
    }

    private function allocation(
        object $import,
        ?string $caseIdHash = null,
        string $eventAt = self::EVENT_AT,
        ?string $notes = null,
        bool $withOccasion = false,
        ?object $assessment = null,
    ): int {
        $hospital = $import->getHospital();

        return (int) AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $this->reference['state'],
            'dispatchArea' => $this->reference['dispatchArea'],
            'speciality' => $this->reference['speciality'],
            'department' => $this->reference['department'],
            'assignment' => $this->reference['assignment'],
            'indicationRaw' => $this->reference['indicationRaw'],
            'indicationNormalized' => null,
            'createdAt' => new \DateTimeImmutable($eventAt),
            'arrivalAt' => new \DateTimeImmutable($eventAt)->modify('+30 minutes'),
            'gender' => AllocationGender::MALE,
            'urgency' => AllocationUrgency::EMERGENCY,
            'transportType' => AllocationTransportType::GROUND,
            'age' => 30,
            'caseIdHash' => $caseIdHash,
            'notes' => $notes,
            'occasion' => $withOccasion ? $this->reference['occasion'] : null,
            'infection' => null,
            'assessment' => $assessment,
        ])->getId();
    }

    private function import(string $createdAt, ?object $hospital = null): object
    {
        return ImportFactory::createOne([
            'hospital' => $hospital ?? $this->hospital,
            'createdBy' => $this->reference['user'],
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    private function newHospital(): object
    {
        return HospitalFactory::createOne([
            'state' => $this->reference['state'],
            'dispatchArea' => $this->reference['dispatchArea'],
        ]);
    }

    /**
     * @return array<string, object>
     */
    private function seedReference(): array
    {
        $state = StateFactory::createOne();

        return [
            'user' => UserFactory::createOne(),
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'speciality' => SpecialityFactory::createOne(),
            'department' => DepartmentFactory::createOne(),
            'assignment' => AssignmentFactory::createOne(),
            'occasion' => OccasionFactory::createOne(),
            'indicationRaw' => IndicationRawFactory::createOne(['code' => 800001]),
        ];
    }
}
