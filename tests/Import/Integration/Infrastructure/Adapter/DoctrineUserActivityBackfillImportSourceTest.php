<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Adapter;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Adapter\DoctrineUserActivityBackfillImportSource;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\Activity\UserActivityBackfillImportRecord;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Uid\Uuid;

/**
 * Successful imports (completed and partial) for `app:user-activity:backfill`, oldest first, with the hospital the
 * activity names. Imports of hospitals without a usable name are left out.
 */
final class DoctrineUserActivityBackfillImportSourceTest extends DatabaseKernelTestCase
{
    public function testSuccessfulImportBecomesARecordWithItsCreatorAndHospital(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne([
            'name' => 'Klinikum Nord',
            'owner' => $alice,
            'publicId' => Uuid::fromString('0e2b6c4a-1d3f-4a5b-8c7d-9e0f1a2b3c4d'),
        ]);
        $this->import($alice, $hospital, ImportStatus::COMPLETED, '2024-02-03 08:15:00');

        $records = $this->source()->successfulImports();

        self::assertCount(1, $records);
        self::assertSame(
            [(int) $alice->getId(), (int) $hospital->getId(), '0e2b6c4a-1d3f-4a5b-8c7d-9e0f1a2b3c4d', 'Klinikum Nord', '2024-02-03 08:15:00'],
            [$records[0]->userId, $records[0]->hospitalId, $records[0]->hospitalPublicId, $records[0]->hospitalName, $records[0]->createdAt->format('Y-m-d H:i:s')],
        );
    }

    public function testOnlyCompletedAndPartialImportsCount(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne(['name' => 'Status Klinik', 'owner' => $alice]);
        $this->import($alice, $hospital, ImportStatus::FAILED, '2024-01-01 10:00:00');
        $this->import($alice, $hospital, ImportStatus::PENDING, '2024-01-02 10:00:00');
        $this->import($alice, $hospital, ImportStatus::CANCELLED, '2024-01-03 10:00:00');
        $this->import($alice, $hospital, ImportStatus::PARTIAL, '2024-01-04 10:00:00');
        $this->import($alice, $hospital, ImportStatus::COMPLETED, '2024-01-05 10:00:00');

        $records = $this->source()->successfulImports();

        self::assertSame(['2024-01-04 10:00:00', '2024-01-05 10:00:00'], $this->createdAts($records));
    }

    public function testRecordsAreOrderedByCreationTimeThenByImport(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $bob = UserFactory::createOne(['username' => 'bob']);
        $carol = UserFactory::createOne(['username' => 'carol']);
        $hospital = HospitalFactory::createOne(['name' => 'Order Klinik', 'owner' => $alice]);
        // Bob's import is saved before Alice's with the same time; Carol's is saved last but is the oldest.
        $this->import($bob, $hospital, ImportStatus::COMPLETED, '2024-03-01 10:00:00');
        $this->import($alice, $hospital, ImportStatus::COMPLETED, '2024-03-01 10:00:00');
        $this->import($carol, $hospital, ImportStatus::COMPLETED, '2024-03-01 09:00:00');

        $records = $this->source()->successfulImports();

        self::assertSame(
            [(int) $carol->getId(), (int) $bob->getId(), (int) $alice->getId()],
            array_map(static fn (UserActivityBackfillImportRecord $record): int => $record->userId, $records),
        );
    }

    public function testHospitalNameIsTrimmed(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne(['name' => '  Klinikum Süd  ', 'owner' => $alice]);
        $this->import($alice, $hospital, ImportStatus::COMPLETED, '2024-04-01 10:00:00');

        $records = $this->source()->successfulImports();

        self::assertSame(['Klinikum Süd'], array_map(static fn (UserActivityBackfillImportRecord $record): string => $record->hospitalName, $records));
    }

    public function testImportsOfAHospitalWithABlankNameAreLeftOut(): void
    {
        $alice = UserFactory::createOne(['username' => 'alice']);
        $hospital = HospitalFactory::createOne(['name' => '   ', 'owner' => $alice]);
        $this->import($alice, $hospital, ImportStatus::COMPLETED, '2024-04-01 10:00:00');

        $records = $this->source()->successfulImports();

        self::assertSame([], $records);
    }

    private function source(): DoctrineUserActivityBackfillImportSource
    {
        return self::getContainer()->get(DoctrineUserActivityBackfillImportSource::class);
    }

    private function import(User $createdBy, Hospital $hospital, ImportStatus $status, string $createdAt): void
    {
        ImportFactory::createOne([
            'createdBy' => $createdBy,
            'hospital' => $hospital,
            'status' => $status,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }

    /**
     * @param list<UserActivityBackfillImportRecord> $records
     *
     * @return list<string>
     */
    private function createdAts(array $records): array
    {
        return array_map(static fn (UserActivityBackfillImportRecord $record): string => $record->createdAt->format('Y-m-d H:i:s'), $records);
    }
}
