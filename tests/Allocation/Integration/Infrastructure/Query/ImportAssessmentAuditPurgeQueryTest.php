<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Assessment;
use App\Allocation\Infrastructure\Factory\AllocationFactory;
use App\Allocation\Infrastructure\Factory\AssessmentFactory;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Allocation\Infrastructure\Query\ImportAssessmentAuditPurgeQuery;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Fixture, audit entries of Assessment:
 *
 * | entry | action | assessment              | occurred at      | candidate |
 * |-------|--------|-------------------------|------------------|-----------|
 * | 1     | create | first, of an allocation | 2025-06-01 12:00 | yes       |
 * | 2     | create | second, of an allocation| 2025-06-03 08:00 | yes       |
 * | 3     | update | first                   | 2025-06-02 10:00 | no        |
 * | 4     | create | 999999, no allocation   | 2025-05-01 10:00 | no        |
 */
#[ResetDatabase]
final class ImportAssessmentAuditPurgeQueryTest extends KernelTestCase
{
    use Factories;

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testCountsTheCreateEntriesOfAssessmentsOfAllocations(): void
    {
        $this->seed();

        self::assertSame(2, $this->query()->countCandidates());
    }

    public function testTheRangeSpansTheCandidates(): void
    {
        $this->seed();

        $range = $this->query()->fetchOccurredAtRange();

        self::assertNotNull($range);
        self::assertSame(['2025-06-01 12:00', '2025-06-03 08:00'], [$range['min']->format('Y-m-d H:i'), $range['max']->format('Y-m-d H:i')]);
    }

    public function testDeleteRemovesOnlyTheCandidates(): void
    {
        $this->seed();

        $deleted = $this->query()->deleteCandidates();

        self::assertSame(2, $deleted);
        self::assertSame(
            ['create 999999', 'update first'],
            self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT action || ' ' || CASE WHEN entity_id = '999999' THEN entity_id ELSE 'first' END FROM audit_log WHERE entity_class = :class ORDER BY action", ['class' => Assessment::class]),
        );
    }

    public function testWithoutCandidatesThereIsNoRange(): void
    {
        self::assertSame(0, $this->query()->countCandidates());
        self::assertNull($this->query()->fetchOccurredAtRange());
    }

    private function seed(): void
    {
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $area = DispatchAreaFactory::createOne(['state' => $state]);
        $hospital = HospitalFactory::createOne(['owner' => null, 'state' => $state, 'dispatchArea' => $area]);
        $import = ImportFactory::createOne(['hospital' => $hospital]);
        SpecialityFactory::createOne();
        DepartmentFactory::createOne();
        AssignmentFactory::createOne();
        IndicationRawFactory::createOne();

        // Without audit entries of their own, so the fixture holds only the four entries above.
        $auditContext = self::getContainer()->get(AuditContext::class);
        $auditContext->pushSuppressedEntityAudit([Assessment::class, Allocation::class]);
        try {
            $first = AssessmentFactory::createOne();
            $second = AssessmentFactory::createOne();
            foreach ([$first, $second] as $assessment) {
                AllocationFactory::createOne(['import' => $import, 'hospital' => $hospital, 'state' => $state, 'dispatchArea' => $area, 'assessment' => $assessment]);
            }
        } finally {
            $auditContext->popSuppressedEntityAudit();
        }

        $this->entry('create', (string) $first->getId(), '2025-06-01 12:00:00');
        $this->entry('create', (string) $second->getId(), '2025-06-03 08:00:00');
        $this->entry('update', (string) $first->getId(), '2025-06-02 10:00:00');
        $this->entry('create', '999999', '2025-05-01 10:00:00');
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function entry(string $action, string $assessmentId, string $occurredAt): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->persist(new AuditEntry(
            new \DateTimeImmutable($occurredAt),
            'purge-test',
            null,
            'messenger',
            $action,
            Assessment::class,
            $assessmentId,
            ['airway' => ['old' => null, 'new' => 'frei']],
            null,
        ));
    }

    private function query(): ImportAssessmentAuditPurgeQuery
    {
        return self::getContainer()->get(ImportAssessmentAuditPurgeQuery::class);
    }
}
