<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Application;

use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\MciCaseFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\PublicId\PublicIdBackfillInterruptedException;
use App\Shared\Application\PublicId\PublicIdBackfillRunControl;
use App\Shared\Application\PublicId\PublicIdBackfillService;
use App\Tests\Shared\Doubles\SteppingClock;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;

/**
 * The backfill reads and writes with SQL, so it runs against the migrated schema. Only `mci_case` and `allocation`
 * may still hold rows without a public id (the reference tables require one since #1398); the tests use
 * `mci_case`, which needs the smaller fixture.
 */
final class PublicIdBackfillServiceTest extends DatabaseKernelTestCase
{
    private const string UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public function testBackfillAssignsAUuidToAnAllocationWithoutPublicId(): void
    {
        self::bootKernel();
        UserFactory::createOne();
        DispatchAreaFactory::createOne(['state' => StateFactory::createOne()]);
        HospitalFactory::createOne();
        ImportFactory::createOne();
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();
        $allocationId = AllocationFactory::createOne()->getId();
        $this->connection()->executeStatement('UPDATE allocation SET public_id = NULL WHERE id = :id', ['id' => $allocationId]);

        $result = $this->service()->run(tables: ['allocation']);

        self::assertSame(1, $result->updatedByTable['allocation'] ?? null);
        self::assertMatchesRegularExpression(
            self::UUID_V4,
            (string) $this->connection()->fetchOne('SELECT public_id FROM allocation WHERE id = :id', ['id' => $allocationId]),
        );
    }

    public function testDryRunCountsTheRowsWithoutPublicIdAndWritesNothing(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);

        $result = $this->service()->run(dryRun: true);

        self::assertFalse($result->completed);
        self::assertSame(2, $result->remainingByTable['mci_case']);
        self::assertSame(0, $result->updatedByTable['mci_case']);
        self::assertSame(2, $this->mciCasesWithoutPublicId());
    }

    /**
     * @param list<string>|null $tables
     */
    #[DataProvider('allTablesSelectors')]
    public function testEveryWayToSelectAllTablesCoversThemInTheConfiguredOrder(?array $tables): void
    {
        self::bootKernel();

        $result = $this->service()->run(dryRun: true, tables: $tables);

        self::assertSame(PublicIdBackfillService::TABLE_ORDER, array_keys($result->remainingByTable));
    }

    /**
     * @return iterable<string, array{list<string>|null}>
     */
    public static function allTablesSelectors(): iterable
    {
        yield 'null' => [null];
        yield 'empty list' => [[]];
        yield 'all' => [['all']];
    }

    public function testSelectedTablesFollowTheConfiguredOrder(): void
    {
        self::bootKernel();

        $result = $this->service()->run(dryRun: true, tables: ['allocation', 'hospital']);

        self::assertSame(['hospital', 'allocation'], array_keys($result->remainingByTable));
    }

    public function testAnUnknownTableIsRejected(): void
    {
        self::bootKernel();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown table(s): unknown_table.');

        $this->service()->run(tables: ['unknown_table']);
    }

    public function testBackfillGivesEveryRowOfTheSelectedTableAPublicId(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(3);

        $result = $this->service()->run(tables: ['mci_case'], batchSize: 2);

        self::assertTrue($result->completed);
        self::assertSame(['mci_case' => 3], $result->updatedByTable);
        self::assertSame(['mci_case' => 0], $result->remainingByTable);
        self::assertSame(0, $this->mciCasesWithoutPublicId());
    }

    public function testARequestedStopInterruptsTheBackfillBeforeTheNextBatch(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(1);
        $control = new PublicIdBackfillRunControl();
        $control->requestStop(\SIGINT);

        $this->expectException(PublicIdBackfillInterruptedException::class);

        $this->service()->run(tables: ['mci_case'], runControl: $control);
    }

    /**
     * Limit 1 s, one row per batch, every clock read 0.6 s later: start 0 s, first batch at 0.6 s, the check before
     * the second batch reads 1.2 s and stops. One of the two rows is left, so the run pauses and also reports the
     * tables it did not reach.
     */
    public function testTheRuntimeLimitPausesTheRunAndReportsTheTablesNotReached(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);

        $result = $this->service(new SteppingClock(0.6))->run(tables: ['mci_case'], batchSize: 1, maxRuntimeSeconds: 1);

        self::assertFalse($result->completed);
        self::assertSame(1, $result->updatedByTable['mci_case']);
        self::assertSame(1, $result->remainingByTable['mci_case']);
        self::assertEqualsCanonicalizing(PublicIdBackfillService::TABLE_ORDER, array_keys($result->remainingByTable));
    }

    /**
     * Limit 1 s, one row per batch, every clock read 0.3 s later: the batches start at 0.3 s and 0.6 s, the empty
     * third read at 0.9 s ends the table. Nothing is left, so the limit reached afterwards does not pause the run.
     */
    public function testTheRuntimeLimitDoesNotPauseARunThatFinishesInTime(): void
    {
        self::bootKernel();
        $this->createMciCasesWithoutPublicId(2);

        $result = $this->service(new SteppingClock(0.3))->run(tables: ['mci_case'], batchSize: 1, maxRuntimeSeconds: 1);

        self::assertTrue($result->completed);
        self::assertSame(['mci_case' => 2], $result->updatedByTable);
    }

    private function createMciCasesWithoutPublicId(int $count): void
    {
        DispatchAreaFactory::createOne(['state' => StateFactory::createOne()]);
        HospitalFactory::createOne();
        ImportFactory::createOne();
        MciCaseFactory::createMany($count);
        $this->connection()->executeStatement('UPDATE mci_case SET public_id = NULL');
    }

    private function mciCasesWithoutPublicId(): int
    {
        return (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM mci_case WHERE public_id IS NULL');
    }

    private function service(?ClockInterface $clock = null): PublicIdBackfillService
    {
        return new PublicIdBackfillService($this->connection(), $clock ?? new MockClock('2026-11-27 10:00:00'));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
