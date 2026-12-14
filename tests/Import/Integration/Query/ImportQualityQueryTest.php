<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\DTO\Quality\ImportQualityImport;
use App\Import\Application\DTO\Quality\ImportQualityReason;
use App\Import\Application\DTO\Quality\ImportQualityReport;
use App\Import\Application\DTO\Quality\ImportQualityScope;
use App\Import\Application\DTO\Quality\ImportQualityValue;
use App\Import\Application\Quality\ImportQualityPeriod;
use App\Import\Application\Quality\RejectReasonFilter;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\Query\ImportQualityQuery;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Hand-checkable fixture for the import quality page (#2113).
 *
 * Today is 08.12.2026; the 30-day period is 09.11.–08.12.2026, the comparison window 11.08.–08.11.2026.
 *
 * | Import    | Hospital | Status    | Type       | Export period         | Rejected rows                                   |
 * |-----------|----------|-----------|------------|-----------------------|-------------------------------------------------|
 * | november  | A        | Completed | Allocation | 01.11.–30.11. (both)  | Geriatrie, Geriatrie, Palliativ + age 150       |
 * | december  | B        | Partial   | Allocation | 15.11.–05.12.         | Neurologie, case id too long (ENR-4711)         |
 * | failed    | A        | Failed    | Allocation | 15.11.–30.11.         | Xyz (not counted)                               |
 * | closure   | A        | Completed | Closure    | 15.11.–30.11.         | Xyz (not counted)                               |
 * | october   | A        | Completed | Allocation | 01.10.–31.10.         | Palliativ (comparison window)                   |
 * | july      | A        | Completed | Allocation | 01.07.–31.07.         | age 200 (before the comparison window)          |
 *
 * The november import overlaps both windows; it counts for both, so its reasons and values are known.
 */
#[ResetDatabase]
final class ImportQualityQueryTest extends KernelTestCase
{
    use Factories;

    private const string DEPARTMENT = 'REF_NOT_FOUND | Reference not found for "department" | field=department | value="%s"';

    private const string DEPARTMENT_REASON = 'REF_NOT_FOUND | Reference not found for "department"';

    private const string AGE = 'age: This value should be between 0 and 130.';

    private const string CASE_ID = 'caseId: This value is too long. It should have 50 characters or less.';

    private ImportQualityQuery $query;

    private EntityManagerInterface $entityManager;

    /** @var array<string, Import> */
    private array $imports = [];

    private Hospital $hospitalA;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(ImportQualityQuery::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->seed();
    }

    public function testReportCountsOnlyPartialAndCompletedAllocationImportsOfThePeriod(): void
    {
        $report = $this->query->report($this->scope());

        self::assertSame(['december', 'november'], array_map(static fn (ImportQualityImport $import): string => $import->name, array_values($report->imports)));
        // november: 100 rows, 96 passed, 4 rejected; december: 50 rows, 48 passed, 2 rejected.
        self::assertSame(150, $report->rowCount());
        self::assertSame(144, $report->rowsPassed());
        self::assertSame(6, $report->rowsRejected());
        self::assertEqualsWithDelta(4.0, $report->rejectionRate(), 0.0001);
    }

    public function testReasonsAreGroupedByFieldAndReasonWithValuesAsSubList(): void
    {
        $report = $this->query->report($this->scope());

        self::assertSame(
            [['department', self::DEPARTMENT_REASON, 4, 2, 2], ['age', 'This value should be between 0 and 130.', 1, 1, 1], ['caseId', 'This value is too long. It should have 50 characters or less.', 1, 1, 1]],
            array_map(static fn (ImportQualityReason $reason): array => [$reason->field, $reason->reason, $reason->rows, $reason->importCount(), $reason->hospitalCount], $report->reasons),
        );

        $department = $report->reasons[0];
        self::assertSame(
            [['Geriatrie', false, 2, 1], ['Neurologie', false, 1, 1], ['Palliativ', false, 1, 1]],
            array_map(static fn (ImportQualityValue $value): array => [$value->value, $value->masked, $value->rows, $value->importCount()], $department->values),
        );
        self::assertSame([(int) $this->imports['november']->getId() => 3, (int) $this->imports['december']->getId() => 1], $department->rowsPerImport);
    }

    public function testNewReasonsAndNewValuesAreComparedWithTheNinetyDaysBefore(): void
    {
        $reasons = $this->reasonsByField($this->query->report($this->scope()));

        // Unknown departments were rejected in october and in november (which overlaps the comparison window too);
        // "Neurologie" only occurs in december.
        self::assertFalse($reasons['department']->isNew);
        self::assertSame(['Geriatrie' => false, 'Neurologie' => true, 'Palliativ' => false], $this->newValues($reasons['department']));
        // The age error of november counts for the comparison window as well, so it is known.
        self::assertFalse($reasons['age']->isNew);
        self::assertTrue($reasons['caseId']->isNew);
        self::assertSame(2, $this->query->report($this->scope())->newReasonCount());
    }

    public function testValuesOfFreeTextCaseNumberAndAgeAreMasked(): void
    {
        $reasons = $this->reasonsByField($this->query->report($this->scope()));

        self::assertSame([['present', true]], array_map(static fn (ImportQualityValue $value): array => [$value->value, $value->masked], $reasons['caseId']->values));
        self::assertSame([['present', true]], array_map(static fn (ImportQualityValue $value): array => [$value->value, $value->masked], $reasons['age']->values));
    }

    public function testHospitalFilterLimitsPeriodAndComparison(): void
    {
        $report = $this->query->report($this->scope((int) $this->hospitalA->getId()));
        $reasons = $this->reasonsByField($report);

        self::assertSame(['november'], array_map(static fn (ImportQualityImport $import): string => $import->name, array_values($report->imports)));
        self::assertSame(3, $reasons['department']->rows);
        self::assertArrayNotHasKey('caseId', $reasons);
    }

    public function testLongerPeriodMovesTheComparisonWindow(): void
    {
        // 90 days: 10.09.–08.12.2026; the october import now counts for the period, july for the comparison.
        $report = $this->query->report(ImportQualityScope::forPeriod(ImportQualityPeriod::Quarter, new \DateTimeImmutable('2026-12-08 12:00:00')));
        $reasons = $this->reasonsByField($report);

        self::assertSame(['december', 'november', 'october'], array_map(static fn (ImportQualityImport $import): string => $import->name, array_values($report->imports)));
        self::assertSame(5, $reasons['department']->rows);
        self::assertFalse($reasons['age']->isNew);
        self::assertTrue($reasons['department']->isNew);
    }

    public function testImportIdsWithReasonRespectValueAndPopulation(): void
    {
        $november = (int) $this->imports['november']->getId();
        $december = (int) $this->imports['december']->getId();

        self::assertSame([$december, $november], $this->query->importIdsWithReason($this->scope(), new RejectReasonFilter('department', self::DEPARTMENT_REASON)));
        self::assertSame([$november], $this->query->importIdsWithReason($this->scope(), new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Geriatrie')));
        self::assertSame([$december], $this->query->importIdsWithReason($this->scope(), new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Neurologie')));
        self::assertSame([$november], $this->query->importIdsWithReason($this->scope(), new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Palliativ')));
        // "Xyz" only occurs in the failed and the closure import.
        self::assertSame([], $this->query->importIdsWithReason($this->scope(), new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Xyz')));
    }

    public function testImportListFilterFindsImportsOfAnyStatus(): void
    {
        $filter = new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Xyz');

        self::assertSame(
            [(int) $this->imports['closure']->getId(), (int) $this->imports['failed']->getId()],
            $this->query->importIdsWithRejectReason($filter),
        );
        self::assertSame([], $this->query->importIdsWithRejectReason(new RejectReasonFilter('department', 'another reason')));
    }

    public function testReasonsStayTheSameWhenTheRawDataRetentionReplacedTheRejectedRowsByCounts(): void
    {
        $filters = [
            new RejectReasonFilter('department', self::DEPARTMENT_REASON),
            new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Geriatrie'),
            new RejectReasonFilter('department', self::DEPARTMENT_REASON, 'Xyz'),
            new RejectReasonFilter('age', 'This value should be between 0 and 130.'),
        ];
        $before = [
            $this->query->report($this->scope())->reasons,
            array_map(fn (RejectReasonFilter $filter): array => $this->query->importIdsWithReason($this->scope(), $filter), $filters),
            array_map(fn (RejectReasonFilter $filter): array => $this->query->importIdsWithRejectReason($filter), $filters),
        ];

        // What ImportRawDataRetention does (#1574): keep the classified reasons as counts, delete the rows.
        foreach ($this->imports as $import) {
            $counts = $this->query->reasonCountsOfImport((int) $import->getId())->toArray();
            $connection = $this->entityManager->getConnection();
            $connection->executeStatement('DELETE FROM import_reject WHERE import_id = ?', [$import->getId()]);
            $connection->executeStatement(
                "UPDATE import SET raw_data_removed_at = '2028-01-01 00:00:00', reject_reason_counts = ? WHERE id = ?",
                [json_encode($counts, \JSON_THROW_ON_ERROR), $import->getId()],
            );
        }

        self::assertSame(0, (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM import_reject'));
        self::assertEquals($before, [
            $this->query->report($this->scope())->reasons,
            array_map(fn (RejectReasonFilter $filter): array => $this->query->importIdsWithReason($this->scope(), $filter), $filters),
            array_map(fn (RejectReasonFilter $filter): array => $this->query->importIdsWithRejectReason($filter), $filters),
        ]);
    }

    private function scope(?int $hospitalId = null): ImportQualityScope
    {
        return ImportQualityScope::forPeriod(ImportQualityPeriod::Month, new \DateTimeImmutable('2026-12-08 12:00:00'), $hospitalId);
    }

    /**
     * @return array<string, ImportQualityReason>
     */
    private function reasonsByField(ImportQualityReport $report): array
    {
        $byField = [];
        foreach ($report->reasons as $reason) {
            $byField[$reason->field] = $reason;
        }

        return $byField;
    }

    /**
     * @return array<string, bool>
     */
    private function newValues(ImportQualityReason $reason): array
    {
        $values = [];
        foreach ($reason->values as $value) {
            $values[$value->value] = $value->isNew;
        }

        return $values;
    }

    private function seed(): void
    {
        $user = UserFactory::createOne(['username' => 'quality-'.bin2hex(random_bytes(4))]);
        $this->hospitalA = HospitalFactory::createOne(['name' => 'Hospital A', 'createdBy' => $user]);
        $hospitalB = HospitalFactory::createOne(['name' => 'Hospital B', 'createdBy' => $user]);

        $this->createImport('july', $this->hospitalA, ImportStatus::COMPLETED, ImportType::ALLOCATION, '2026-07-01', '2026-07-31', '2026-08-01', [
            [self::AGE, ['alter' => '200']],
        ]);
        $this->createImport('october', $this->hospitalA, ImportStatus::COMPLETED, ImportType::ALLOCATION, '2026-10-01', '2026-10-31', '2026-11-01', [
            [\sprintf(self::DEPARTMENT, 'Palliativ'), []],
        ]);
        $this->createImport('november', $this->hospitalA, ImportStatus::COMPLETED, ImportType::ALLOCATION, '2026-11-01', '2026-11-30', '2026-12-01', [
            [\sprintf(self::DEPARTMENT, 'Geriatrie'), []],
            [\sprintf(self::DEPARTMENT, 'Geriatrie'), []],
            [\sprintf(self::DEPARTMENT, 'Palliativ'), []],
            [self::AGE, ['alter' => '150']],
        ], rowCount: 100);
        $this->createImport('failed', $this->hospitalA, ImportStatus::FAILED, ImportType::ALLOCATION, '2026-11-15', '2026-11-30', '2026-12-02', [
            [\sprintf(self::DEPARTMENT, 'Xyz'), []],
        ]);
        $this->createImport('closure', $this->hospitalA, ImportStatus::COMPLETED, ImportType::CLOSURE, '2026-11-15', '2026-11-30', '2026-12-03', [
            [\sprintf(self::DEPARTMENT, 'Xyz'), []],
        ]);
        $this->createImport('december', $hospitalB, ImportStatus::PARTIAL, ImportType::ALLOCATION, '2026-11-15', '2026-12-05', '2026-12-06', [
            [\sprintf(self::DEPARTMENT, 'Neurologie'), []],
            [self::CASE_ID, ['enr' => 'ENR-4711']],
        ], rowCount: 50);

        $this->entityManager->flush();
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $rejects message and row per rejected row
     */
    private function createImport(string $name, Hospital $hospital, ImportStatus $status, ImportType $type, string $exportFrom, string $exportUntil, string $createdAt, array $rejects, int $rowCount = 10): void
    {
        $import = ImportFactory::createOne([
            'name' => $name,
            'hospital' => $hospital,
            'status' => $status,
            'type' => $type,
            'rowCount' => $rowCount,
            'rowsPassed' => $rowCount - \count($rejects),
            'rowsRejected' => \count($rejects),
            'exportStartsAt' => new \DateTimeImmutable($exportFrom.' 00:00:00'),
            'exportEndsAt' => new \DateTimeImmutable($exportUntil.' 23:59:00'),
            'createdAt' => new \DateTimeImmutable($createdAt.' 10:00:00'),
            'createdBy' => $hospital->getCreatedBy(),
        ]);

        foreach ($rejects as $line => [$message, $row]) {
            $reject = new ImportReject();
            $reject->setImport($import);
            $reject->setLineNumber($line + 2);
            $reject->setMessages([$message]);
            $reject->setRow($row);
            $this->entityManager->persist($reject);
        }

        $this->imports[$name] = $import;
    }
}
