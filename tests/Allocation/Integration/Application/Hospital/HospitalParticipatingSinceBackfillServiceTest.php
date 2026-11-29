<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Hospital;

use App\Allocation\Application\Hospital\DTO\HospitalParticipatingSinceBackfillRow;
use App\Allocation\Application\Hospital\HospitalParticipatingSinceBackfillService;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Allocation\Support\SeedsParticipatingSinceHistory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class HospitalParticipatingSinceBackfillServiceTest extends KernelTestCase
{
    use Factories;
    use SeedsParticipatingSinceHistory;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheAuditEntryWinsOverAnEarlierImport(): void
    {
        $hospital = $this->participatingHospitalWithoutSince('Priority Klinik');
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => UserFactory::createOne(), 'status' => ImportStatus::COMPLETED, 'createdAt' => new \DateTimeImmutable('2021-01-01 08:00:00')]);
        $this->hospitalAudit($hospital, 'create', ['isParticipating' => ['old' => null, 'new' => true]], '2026-05-10 09:15:00');

        $rows = $this->service()->apply();

        self::assertSame([['Priority Klinik', 'audit', '2026-05-10 09:15']], $this->summary($rows));
        self::assertSame('2026-05-10 09:15:00', $this->storedParticipatingSince($hospital));
    }

    public function testWithoutAuditTheFirstSuccessfulImportIsUsed(): void
    {
        $hospital = $this->participatingHospitalWithoutSince('Import Klinik');
        $user = UserFactory::createOne();
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user, 'status' => ImportStatus::FAILED, 'createdAt' => new \DateTimeImmutable('2020-01-01 00:00:00')]);
        ImportFactory::createOne(['hospital' => $hospital, 'createdBy' => $user, 'status' => ImportStatus::PARTIAL, 'createdAt' => new \DateTimeImmutable('2022-09-03 14:45:00')]);

        $rows = $this->service()->apply();

        self::assertSame([['Import Klinik', 'import', '2022-09-03 14:45']], $this->summary($rows), 'a failed import does not count, a partial one does');
        self::assertSame('2022-09-03 14:45:00', $this->storedParticipatingSince($hospital));
    }

    public function testWithoutHistoryTheDateStaysEmpty(): void
    {
        $hospital = $this->participatingHospitalWithoutSince('Empty Klinik');

        $rows = $this->service()->apply();

        self::assertSame([['Empty Klinik', null, null]], $this->summary($rows));
        self::assertNull($this->storedParticipatingSince($hospital));
    }

    public function testFilledAndNonParticipatingHospitalsAreNotCandidates(): void
    {
        $filled = HospitalFactory::createOne(['name' => 'Already Filled', 'isParticipating' => true, 'participatingSince' => new \DateTimeImmutable('2024-02-01 00:00:00')]);
        $nonParticipating = HospitalFactory::createOne(['name' => 'Not Participating', 'isParticipating' => false]);
        $this->clearParticipatingSince((int) $nonParticipating->getId());

        $rows = $this->service()->apply();

        self::assertSame([], $rows);
        self::assertSame('2024-02-01 00:00:00', $this->storedParticipatingSince($filled));
    }

    public function testThePreviewWritesNothing(): void
    {
        $hospital = $this->participatingHospitalWithoutSince('Audit Klinik');
        $this->hospitalAudit($hospital, 'update', ['isParticipating' => ['old' => false, 'new' => true]], '2026-04-02 11:30:00');

        $rows = $this->service()->preview();

        self::assertSame([['Audit Klinik', 'audit', '2026-04-02 11:30']], $this->summary($rows));
        self::assertNull($this->storedParticipatingSince($hospital));
    }

    /**
     * @param list<HospitalParticipatingSinceBackfillRow> $rows
     *
     * @return list<array{string, ?string, ?string}> name, source, reconstructed date
     */
    private function summary(array $rows): array
    {
        return array_map(static fn (HospitalParticipatingSinceBackfillRow $row): array => [$row->hospitalName, $row->source, $row->participatingSince?->format('Y-m-d H:i')], $rows);
    }

    private function service(): HospitalParticipatingSinceBackfillService
    {
        return self::getContainer()->get(HospitalParticipatingSinceBackfillService::class);
    }
}
