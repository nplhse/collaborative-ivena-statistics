<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query;

use App\Allocation\Application\DTO\SampleAllocation;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\IndicationRawOccurrenceQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class IndicationRawOccurrenceQueryTest extends KernelTestCase
{
    private IndicationRawOccurrenceQuery $query;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(IndicationRawOccurrenceQuery::class);
    }

    public function testCountOpenAndBySegment(): void
    {
        IndicationRawFactory::createOne(['code' => 901, 'name' => 'Open Raw']);
        IndicationRawFactory::createOne([
            'code' => 902,
            'name' => 'Matched Raw',
            'reviewStatus' => IndicationRawReviewStatus::Matched,
        ]);

        self::assertSame(1, $this->query->countOpen());
        self::assertSame(1, $this->query->countBySegment('unreviewed'));
        self::assertSame(1, $this->query->countBySegment('matched'));
        self::assertSame(1, $this->query->countBySegment('unknown-segment'));
    }

    public function testFetchCountsForIdsReturnsEmptyForEmptyInput(): void
    {
        self::assertSame([], $this->query->fetchCountsForIds([]));
    }

    public function testFetchOccurrenceCountAndSampleAllocations(): void
    {
        $raw = IndicationRawFactory::createOne(['code' => 903, 'name' => 'Occurrence Raw']);
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'createdBy' => $user,
            'name' => 'Occurrence Hospital',
        ]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);

        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();

        AllocationFactory::createOne([
            'import' => $import,
            'hospital' => $hospital,
            'state' => $state,
            'dispatchArea' => $dispatchArea,
            'indicationRaw' => $raw,
            'gender' => AllocationGender::MALE,
            'transportType' => AllocationTransportType::GROUND,
            'urgency' => AllocationUrgency::EMERGENCY,
            'age' => 67,
            'indicationNormalized' => IndicationNormalizedFactory::createOne(['code' => 904, 'name' => 'Assigned Indication']),
            'secondaryIndicationRaw' => IndicationRawFactory::createOne(['code' => 905, 'name' => 'Secondary Raw']),
            'secondaryIndicationNormalized' => null,
            'department' => DepartmentFactory::createOne(['name' => 'Cardiology']),
        ]);

        self::assertSame(1, $this->query->fetchOccurrenceCount((int) $raw->getId()));

        $samples = $this->query->fetchSampleAllocations((int) $raw->getId(), null);
        self::assertCount(1, $samples);
        self::assertSame('Occurrence Hospital', $samples[0]->hospitalName);
        // The assigned indication comes before the raw one; without an assignment the raw one is shown.
        self::assertSame([904, 'Assigned Indication'], [$samples[0]->indicationCode, $samples[0]->indicationName]);
        self::assertSame([905, 'Secondary Raw'], [$samples[0]->secondaryIndicationCode, $samples[0]->secondaryIndicationName]);
        self::assertSame(['Cardiology', 'M', 67, 1], [$samples[0]->departmentName, $samples[0]->gender, $samples[0]->age, $samples[0]->urgency]);

        // Restricted to the viewer's hospitals (#1566): the own hospital keeps the sample, others and none drop it.
        self::assertCount(1, $this->query->fetchSampleAllocations((int) $raw->getId(), [(int) $hospital->getId()]));
        self::assertSame([], $this->query->fetchSampleAllocations((int) $raw->getId(), [(int) $hospital->getId() + 1]));
        self::assertSame([], $this->query->fetchSampleAllocations((int) $raw->getId(), []));
    }

    /**
     * Seven allocations of one hospital, created on 1 to 7 March. The raw indication is the primary one on days 1, 3, 5
     * and 7, the secondary one on days 2, 5 and 6 (day 5: both), and day 4 does not name it. Newest first, without day 4
     * and with day 5 once: 7, 6, 5, 3, 2, and with a limit of 2: 7, 6.
     */
    public function testSampleAllocationsAreTheNewestOfBothColumns(): void
    {
        $raw = IndicationRawFactory::createOne(['code' => 906, 'name' => 'Sampled Raw']);
        $other = IndicationRawFactory::createOne(['code' => 907, 'name' => 'Other Raw']);
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();
        $dispatchArea = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['state' => $state, 'dispatchArea' => $dispatchArea, 'createdBy' => $user]);
        $import = ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        OccasionFactory::createOne();
        foreach ([1 => [$raw, null], 2 => [$other, $raw], 3 => [$raw, $other], 4 => [$other, null], 5 => [$raw, $raw], 6 => [$other, $raw], 7 => [$raw, null]] as $day => [$primary, $secondary]) {
            AllocationFactory::createOne([
                'import' => $import,
                'hospital' => $hospital,
                'state' => $state,
                'dispatchArea' => $dispatchArea,
                'indicationRaw' => $primary,
                'secondaryIndicationRaw' => $secondary,
                'createdAt' => new \DateTimeImmutable(sprintf('2026-03-%02d 12:00', $day)),
            ]);
        }

        self::assertSame(['7', '6', '5', '3', '2'], $this->sampleDays((int) $raw->getId(), null));
        self::assertSame(['7', '6'], $this->sampleDays((int) $raw->getId(), [(int) $hospital->getId()], 2));
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<string>
     */
    private function sampleDays(int $rawId, ?array $hospitalIds, int $limit = 5): array
    {
        return array_map(
            static fn (SampleAllocation $sample): string => $sample->createdAt->format('j'),
            $this->query->fetchSampleAllocations($rawId, $hospitalIds, $limit),
        );
    }
}
