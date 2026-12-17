<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure\Matching;

use App\Allocation\Application\Identity\AllocationIdentityKey;
use App\Allocation\Domain\Entity\Allocation;
use App\Import\Application\Event\ImportCompleted;
use App\Import\Application\Event\ImportFailed;
use App\Import\Application\Service\ImportAllocationDeduplicationService;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Application\Service\ImportPreviousRunCleanupService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationSample;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationStratum;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationVerdict;
use Cois\Plugin\EdVisit\Infrastructure\Matching\CarryOver\MatchDecisionRestorer;
use Cois\Plugin\EdVisit\Infrastructure\Query\MatchCarryOverReportQuery;
use Cois\Plugin\EdVisit\Tests\Support\EffectiveAssignments;
use Cois\Plugin\EdVisit\Tests\Support\MatchingDataFixtures;
use Cois\Plugin\EdVisit\UI\Import\MatchCarryOverImportSection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Carry-over of manual match decisions when an allocation import is reprocessed (ADR 050, #2108).
 *
 * Fixture, all on 12 October 2026, every pair 9 points (0.9697, automatic link) as in EncounterMatcherTest:
 *
 * | Allocation | Visit | After the first matcher run | Person decides |
 * |---|---|---|---|
 * | A1 10:00 | V1 10:05 | auto_accepted | confirmed |
 * | A2 12:00 | V2 12:05 | auto_accepted | rejected |
 * | A3 14:00 | V3 14:05 | auto_accepted | — |
 *
 * The rerun is simulated: the real cleanup (rerun participants and data removers) runs, the import's allocations are
 * written again with new ids (optionally changed), then ImportCompleted is dispatched as after a successful run.
 * The matcher runs synchronously in tests, after the restore.
 */
#[ResetDatabase]
final class MatchCarryOverTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use EncounterDataFixtures;
    use Factories;
    use MatchingDataFixtures;

    private const string DECIDED_AT = '2026-11-12 09:30:00';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-20 08:00:00');
    }

    public function testAnUnchangedReprocessRestoresBothDecisionsAndTheMatcherRelinksTheRest(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3], 'decider' => $decider] = $this->arrange();

        $this->rerun($ivena);

        // 2 decisions kept and restored (A1 confirmed, A2 rejected); A3's automatic link comes from the matcher.
        self::assertSame(['restored' => 2, 'dropped' => 0, 'ambiguous' => 0], $this->counts($ivena));
        [$a1, $a2, $a3] = $this->allocationIds($ivena);
        self::assertSame([
            sprintf('%d-%d confirmed 0.9697', $a1, $v1),
            sprintf('%d-%d rejected 0.9697', $a2, $v2),
            sprintf('%d-%d auto_accepted 0.9697', $a3, $v3),
        ], $this->matchRows($this->hospitalOf($ivena)));

        $restored = $this->match($a1, $v1);
        self::assertSame($decider, $restored->getDecidedBy()?->getId(), 'The original decider is kept.');
        self::assertEquals(new \DateTimeImmutable(self::DECIDED_AT), $restored->getDecidedAt());
        self::assertSame(1, $restored->getPass());
        self::assertSame('1.2.0', $restored->getMatcherVersion());
        self::assertSame([$v1 => $a1, $v2 => null, $v3 => $a3], $this->assignments([$v1, $v2, $v3]));
        self::assertSame($decider, $this->assignedBy($v1));
        self::assertSame(2, $this->auditedInserts(), 'Both restored rows are audited under encounter.match.carried_over.');
    }

    public function testAChangedKeyDropsItsDecisionAndTheMatcherLinksThePairAutomatically(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2]] = $this->arrange();

        // A parser fix changes A1's age 70 → 71: another carry-over key.
        $this->rerun($ivena, static fn (array $row): array => '10:00' === substr((string) $row['arrival_at'], 11, 5) ? ['age' => 71] + $row : $row);

        self::assertSame(['restored' => 1, 'dropped' => 1, 'ambiguous' => 0], $this->counts($ivena));
        [$a1, $a2] = $this->allocationIds($ivena);
        // A1' with age 71: time +4, sex +2, age +1, route +1 = 8 points alone, 256 / 272 = 0.9412, linked again
        // automatically, but no longer as a confirmed decision.
        $rows = $this->matchRows($this->hospitalOf($ivena));
        self::assertContains(sprintf('%d-%d auto_accepted 0.9412', $a1, $v1), $rows);
        self::assertContains(sprintf('%d-%d rejected 0.9697', $a2, $v2), $rows);
    }

    public function testAKeyOfTwoAllocationsIsAmbiguous(): void
    {
        ['ivena' => $ivena, 'visits' => [, $v2]] = $this->arrange();

        // A1 written twice: the deduplication after a real run keeps one of them; here both stay, so A1's key
        // matches two allocations.
        $this->rerun($ivena, static fn (array $row): array => $row, duplicateAt: '10:00');

        self::assertSame(['restored' => 1, 'dropped' => 0, 'ambiguous' => 1], $this->counts($ivena));
        $ids = $this->allocationIds($ivena);
        self::assertContains(sprintf('%d-%d rejected 0.9697', $ids[2], $v2), $this->matchRows($this->hospitalOf($ivena)));
        self::assertSame(0, $this->decisionsOf($ids[0]) + $this->decisionsOf($ids[1]), 'Neither copy of A1 gets the confirmation.');
    }

    public function testADecisionWhosePartnerIsGoneOrLinkedElsewhereIsDropped(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2]] = $this->arrange();
        $hospital = $this->hospitalOf($ivena);
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);

        // Between cleanup and restore: V1 is confirmed for an allocation of another import, V2's visit is deleted.
        $other = $this->allocationAt($hospital, $this->encounterImport($hospital, 'IVENA other', ImportType::ALLOCATION), '10:02');
        $this->insertDecision((int) $other->getId(), $v1, MatchStatus::Confirmed);
        $this->connection()->executeStatement('DELETE FROM ed_visit WHERE encounter_id = ?', [$v2]);
        $this->connection()->executeStatement('DELETE FROM encounter WHERE id = ?', [$v2]);
        $this->writeAgain($rows);
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        // A1's confirmation: V1 is linked to the other allocation. A2's rejection: V2 is gone.
        self::assertSame(['restored' => 0, 'dropped' => 2, 'ambiguous' => 0], $this->counts($ivena));
        self::assertSame([$v1 => (int) $other->getId()], $this->assignments([$v1]));
    }

    public function testAPairDecidedBeforeTheRestoreKeepsThatDecision(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2]] = $this->arrange();
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);
        $this->writeAgain($rows);

        // A person decided the new pairs already: A1′–V1 rejected (against the kept confirmation), A2′–V2 rejected
        // (the same as the kept decision).
        [$a1, $a2] = $this->allocationIds($ivena);
        $this->insertDecision($a1, $v1, MatchStatus::Rejected);
        $this->insertDecision($a2, $v2, MatchStatus::Rejected);
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        self::assertSame(['restored' => 1, 'dropped' => 1, 'ambiguous' => 0], $this->counts($ivena));
        self::assertContains(sprintf('%d-%d rejected -', $a1, $v1), $this->matchRows($this->hospitalOf($ivena)));
        self::assertSame(2, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM encounter_match WHERE status = 'rejected'"), 'Nothing written twice.');
    }

    public function testTwoKeptLinksClaimingOneVisitAreAmbiguous(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1]] = $this->arrange();
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);
        $this->writeAgain($rows);

        // A second kept confirmation of V1, for A3's key: two kept links claim V1, neither is restored.
        [, , $a3] = $this->allocationIds($ivena);
        $fingerprint = $this->connection()->fetchOne('SELECT '.AllocationIdentityKey::eventFingerprintSql('a').' FROM allocation a WHERE a.id = ?', [$a3]);
        $this->connection()->executeStatement(
            'INSERT INTO encounter_match_carry_over_item (carry_over_id, case_id_hash, event_fingerprint, source_allocation_id, encounter_id, status, contributions, time_anchor, time_difference_minutes, decided_at, created_at)
             SELECT carry_over_id, case_id_hash, ?, 0, encounter_id, status, contributions, time_anchor, time_difference_minutes, decided_at, created_at
             FROM encounter_match_carry_over_item WHERE encounter_id = ?',
            [$fingerprint, $v1],
        );
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        self::assertSame(['restored' => 1, 'dropped' => 0, 'ambiguous' => 2], $this->counts($ivena));
    }

    public function testAFailedRestoreLeavesTheImportAndKeepsTheCarryOverPending(): void
    {
        ['ivena' => $ivena] = $this->arrange();
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);
        $this->writeAgain($rows);
        $this->connection()->executeStatement("UPDATE encounter_match_carry_over_item SET time_anchor = 'unknown'");

        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        $report = $this->report($ivena);
        self::assertNotNull($report);
        self::assertNull($report['restoredAt'], 'Still pending for the next successful run.');
        self::assertTrue($this->encounterEntityManager()->isOpen(), 'Later listeners get an open entity manager.');
    }

    /**
     * Validation sample of the fixture plus A4 16:00 without visit and an allocation B of another import:
     *
     * | Position | Item | Verdict |
     * |---|---|---|
     * | 1 | automatic A3–V3 | correct |
     * | 2 | unlinked allocation A4 | no partner |
     * | 3 | automatic A2–V2, drawn before the plausibility flag was recorded (null) | none yet |
     * | 4 | automatic B–V1 (another import) | wrong |
     */
    public function testAnUnchangedReprocessRestoresTheValidationItemsInTheirSampleAndPosition(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3], 'decider' => $decider] = $this->arrange();
        $sample = $this->arrangeSample($ivena, $v1, $v2, $v3, $decider);

        $this->rerun($ivena);

        self::assertSame([3, 0, 0], $this->validationCounts($ivena));
        [, $a2, $a3, $a4] = $this->allocationIds($ivena);
        self::assertSame([
            sprintf('1 automatic %d-%d correct %d 2026-11-13 10:00:00 decisive=0', $a3, $v3, $decider),
            sprintf('2 unlinked_allocation %d- no_partner %d 2026-11-13 10:05:00 decisive=-', $a4, $decider),
            sprintf('3 automatic %d-%d - - - decisive=-', $a2, $v2),
            sprintf('4 automatic %d-%d wrong %d 2026-11-13 10:10:00 decisive=0', $sample['other'], $v1, $decider),
        ], $this->validationRows($sample['id']));
        self::assertSame(3, (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE intent = ? AND entity_class = ? AND action = ?',
            [MatchDecisionRestorer::INTENT_CARRIED_OVER, MatchValidationItem::class, 'create'],
        ));
    }

    public function testAValidationItemWhoseAllocationChangedIsDropped(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3], 'decider' => $decider] = $this->arrange();
        $sample = $this->arrangeSample($ivena, $v1, $v2, $v3, $decider);

        // A4's age changes 70 → 71: its item at position 2 is dropped, the others come back.
        $this->rerun($ivena, static fn (array $row): array => '16:00' === substr((string) $row['arrival_at'], 11, 5) ? ['age' => 71] + $row : $row);

        self::assertSame([2, 1, 0], $this->validationCounts($ivena));
        self::assertSame([1, 3, 4], array_map(static fn (string $row): int => (int) $row, $this->validationRows($sample['id'])));
    }

    public function testDeletingTheImportRemovesItsValidationItemsAsBefore(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3], 'decider' => $decider] = $this->arrange();
        $sample = $this->arrangeSample($ivena, $v1, $v2, $v3, $decider);

        $import = $this->encounterEntityManager()->find(Import::class, $ivena->getId());
        self::assertInstanceOf(Import::class, $import);
        $this->deletionService()->delete($import);

        self::assertSame([4], array_map(static fn (string $row): int => (int) $row, $this->validationRows($sample['id'])));
    }

    /**
     * E6: a newer export contains the same three allocations. The deduplication after its import keeps the newer rows
     * and deletes A1–A3 of the older import; their decisions move to the kept rows with the same key.
     */
    public function testTheDeduplicationMovesTheDecisionsToTheKeptAllocations(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3], 'decider' => $decider] = $this->arrange();
        $hospital = $this->hospitalOf($ivena);
        $newer = $this->encounterImport($hospital, 'IVENA newer', ImportType::ALLOCATION);
        // The deduplication keeps the rows of the newest import (import.created_at), which the factory sets at random.
        $this->connection()->executeStatement("UPDATE import SET created_at = CASE WHEN id = ? THEN '2026-11-15 10:00:00'::timestamp ELSE '2026-11-01 10:00:00'::timestamp END WHERE id IN (?, ?)", [$newer->getId(), $newer->getId(), $ivena->getId()]);
        $this->writeAgain(array_map(static fn (array $row): array => ['import_id' => $newer->getId()] + $row, $this->allocationRows($ivena)));

        $service = self::getContainer()->get(ImportAllocationDeduplicationService::class);
        self::assertInstanceOf(ImportAllocationDeduplicationService::class, $service);
        $import = $this->encounterEntityManager()->find(Import::class, $newer->getId());
        self::assertInstanceOf(Import::class, $import);
        $result = $service->deduplicateForImport($import);
        $this->dispatch(new ImportCompleted((int) $newer->getId()));

        self::assertSame(3, $result->deletedFromOtherImports, 'A1–A3 of the older import are the duplicates.');
        self::assertSame([], $this->allocationIds($ivena));
        self::assertSame(['restored' => 2, 'dropped' => 0, 'ambiguous' => 0], $this->counts($newer));
        [$a1, $a2, $a3] = $this->allocationIds($newer);
        self::assertSame([
            sprintf('%d-%d confirmed 0.9697', $a1, $v1),
            sprintf('%d-%d rejected 0.9697', $a2, $v2),
            sprintf('%d-%d auto_accepted 0.9697', $a3, $v3),
        ], $this->matchRows($hospital));
        self::assertSame($decider, $this->match($a1, $v1)->getDecidedBy()?->getId());
    }

    public function testAHospitalWithoutEncounterDataKeepsNothingWhenDuplicatesGo(): void
    {
        $hospital = $this->encounterHospital();
        $older = $this->encounterImport($hospital, 'IVENA older', ImportType::ALLOCATION);
        $newer = $this->encounterImport($hospital, 'IVENA newer', ImportType::ALLOCATION);
        $this->connection()->executeStatement("UPDATE import SET created_at = CASE WHEN id = ? THEN '2026-11-15 10:00:00'::timestamp ELSE '2026-11-01 10:00:00'::timestamp END WHERE id IN (?, ?)", [$newer->getId(), $newer->getId(), $older->getId()]);
        $this->allocationAt($hospital, $older, '10:00');
        $this->writeAgain(array_map(static fn (array $row): array => ['import_id' => $newer->getId()] + $row, $this->allocationRows($older)));

        $service = self::getContainer()->get(ImportAllocationDeduplicationService::class);
        self::assertInstanceOf(ImportAllocationDeduplicationService::class, $service);
        $import = $this->encounterEntityManager()->find(Import::class, $newer->getId());
        self::assertInstanceOf(Import::class, $import);

        self::assertSame(1, $service->deduplicateForImport($import)->deletedFromOtherImports);
        self::assertNull($this->report($newer), 'No ED visits, so no decisions to keep.');
    }

    public function testAnUploadWithoutDuplicatesKeepsNoCarryOver(): void
    {
        ['ivena' => $ivena] = $this->arrange();
        $hospital = $this->hospitalOf($ivena);
        $other = $this->encounterImport($hospital, 'IVENA other', ImportType::ALLOCATION);
        $this->allocationAt($hospital, $other, '18:00');

        $service = self::getContainer()->get(ImportAllocationDeduplicationService::class);
        self::assertInstanceOf(ImportAllocationDeduplicationService::class, $service);
        $import = $this->encounterEntityManager()->find(Import::class, $other->getId());
        self::assertInstanceOf(Import::class, $import);
        $service->deduplicateForImport($import);

        self::assertNull($this->report($other));
    }

    public function testAFailedRunKeepsTheDecisionsForTheNextSuccessfulRun(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1]] = $this->arrange();
        $rows = $this->allocationRows($ivena);

        // First attempt: cleanup, then the run fails.
        $this->cleanup($ivena);
        $this->dispatch(new ImportFailed((int) $ivena->getId(), 'parse error'));
        $pending = $this->report($ivena);
        self::assertNotNull($pending);
        self::assertNull($pending['restoredAt'], 'Still pending.');

        // Second attempt: a cleanup with nothing left to keep must not lose the kept decisions.
        $this->cleanup($ivena);
        $this->writeAgain($rows);
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        self::assertSame(['restored' => 2, 'dropped' => 0, 'ambiguous' => 0], $this->counts($ivena));
        self::assertSame(1, $this->decisionsOf($this->allocationIds($ivena)[0]));
        self::assertSame([$v1 => $this->allocationIds($ivena)[0]], $this->assignments([$v1]));
    }

    public function testAPendingCarryOverOlderThanTheRetentionPeriodRestoresNothing(): void
    {
        ['ivena' => $ivena] = $this->arrange();
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);
        $this->writeAgain($rows);

        // 91 days later (retention 90 days).
        self::mockTime('2027-02-19 08:00:00');
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));

        self::assertSame(['restored' => 0, 'dropped' => 2, 'ambiguous' => 0], $this->counts($ivena));
    }

    public function testDeletingTheImportKeepsTodaysBehaviour(): void
    {
        ['ivena' => $ivena, 'visits' => [$v1, $v2, $v3]] = $this->arrange();

        $import = $this->encounterEntityManager()->find(Import::class, $ivena->getId());
        self::assertInstanceOf(Import::class, $import);
        $this->deletionService()->delete($import);

        self::assertSame([], $this->matchRows($this->hospitalOf($ivena)), 'Links and decisions go with the allocations.');
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM encounter_match_carry_over'), 'Nothing is kept.');
        self::assertSame([$v1 => null, $v2 => null, $v3 => null], $this->assignments([$v1, $v2, $v3]));
    }

    public function testTheImportPageShowsTheCountsToReviewersOnly(): void
    {
        ['ivena' => $ivena] = $this->arrange();
        $import = $this->encounterEntityManager()->find(Import::class, $ivena->getId());
        self::assertInstanceOf(Import::class, $import);
        self::assertNull($this->section(true)->section($import), 'No carry-over yet.');

        $this->rerun($ivena);
        $import = $this->encounterEntityManager()->find(Import::class, $ivena->getId());
        self::assertInstanceOf(Import::class, $import);

        $section = $this->section(true)->section($import);
        self::assertNotNull($section);
        self::assertSame('@EdVisit/import/_match_carry_over.html.twig', $section->template);
        self::assertEquals([
            'restoredAt' => new \DateTimeImmutable('2026-11-20 08:00:00'),
            'restored' => 2,
            'dropped' => 0,
            'ambiguous' => 0,
            'validationRestored' => 0,
            'validationDropped' => 0,
            'validationAmbiguous' => 0,
            'replacedVisits' => 0,
        ], $section->context['carry_over']);
        self::assertNull($this->section(false)->section($import));

        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(\Twig\Environment::class, $twig);
        $html = $twig->render($section->template, $section->context);
        self::assertStringContainsString('2 decisions restored, 0 dropped, 0 ambiguous.', $html);
        self::assertStringContainsString('/tools/encounter-review/'.$this->hospitalOf($ivena)->getId(), $html);
    }

    public function testTheEdVisitImportPageShowsTheReplacementReport(): void
    {
        $hospital = $this->encounterHospital();
        $ed = $this->encounterImport($hospital, 'ED');
        // As VisitReplacement writes it after a reprocess: 2 visits replaced, 1 link offered again, 1 decision dropped,
        // 1 visit ambiguous.
        $this->connection()->executeStatement(
            "INSERT INTO encounter_match_carry_over (import_id, hospital_id, days, prepared_at, restored_at, restored, dropped, ambiguous, replaced_visits)
             VALUES (?, ?, '[]', '2026-11-20 08:00:00', '2026-11-20 08:00:00', 1, 1, 1, 2)",
            [$ed->getId(), $hospital->getId()],
        );
        $import = $this->encounterEntityManager()->find(Import::class, $ed->getId());
        self::assertInstanceOf(Import::class, $import);

        $section = $this->section(true)->section($import);
        self::assertNotNull($section);
        self::assertTrue($section->context['ed_visit']);
        $twig = self::getContainer()->get('twig');
        self::assertInstanceOf(\Twig\Environment::class, $twig);
        self::assertStringContainsString(
            '2 visits with changed times kept their case: 1 confirmed link offered again for review, 1 decision dropped. 1 visit was ambiguous and got a new case.',
            $twig->render($section->template, $section->context),
        );
    }

    /**
     * @return array{ivena: Import, visits: list<int>, decider: int}
     */
    private function arrange(): array
    {
        $hospital = $this->encounterHospital();
        $ivena = $this->encounterImport($hospital, 'IVENA', ImportType::ALLOCATION);
        $ed = $this->encounterImport($hospital, 'ED');
        $a1 = $this->allocationAt($hospital, $ivena, '10:00');
        $a2 = $this->allocationAt($hospital, $ivena, '12:00');
        $a3 = $this->allocationAt($hospital, $ivena, '14:00');
        $visits = [$this->visitAt($hospital, $ed, '10:05'), $this->visitAt($hospital, $ed, '12:05'), $this->visitAt($hospital, $ed, '14:05')];
        $this->matchDay($hospital);
        self::assertCount(3, $this->matchRows($hospital));

        $decider = UserFactory::createOne();
        $this->decide($a1, $visits[0], MatchStatus::Confirmed, $decider);
        $this->decide($a2, $visits[1], MatchStatus::Rejected, $decider);
        unset($a3);

        return ['ivena' => $ivena, 'visits' => $visits, 'decider' => (int) $decider->getId()];
    }

    /**
     * Cleanup as before a rerun, the allocations written again (changed by $change), then the successful end.
     *
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $change
     */
    private function rerun(Import $ivena, ?callable $change = null, ?string $duplicateAt = null): void
    {
        $rows = $this->allocationRows($ivena);
        $this->cleanup($ivena);
        if (null !== $change) {
            $rows = array_map($change, $rows);
        }
        if (null !== $duplicateAt) {
            foreach ($rows as $row) {
                if ($duplicateAt === substr((string) $row['arrival_at'], 11, 5)) {
                    array_unshift($rows, $row);
                    break;
                }
            }
        }
        $this->writeAgain($rows);
        $this->dispatch(new ImportCompleted((int) $ivena->getId()));
    }

    private function cleanup(Import $ivena): void
    {
        $this->encounterEntityManager()->clear();
        $import = $this->encounterEntityManager()->find(Import::class, $ivena->getId());
        self::assertInstanceOf(Import::class, $import);
        $service = self::getContainer()->get(ImportPreviousRunCleanupService::class);
        self::assertInstanceOf(ImportPreviousRunCleanupService::class, $service);
        $service->cleanup($import);
        $this->encounterEntityManager()->clear();
    }

    /**
     * @return list<array<string, mixed>> the import's allocation rows without id and public id, ordered by arrival
     */
    private function allocationRows(Import $ivena): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM allocation WHERE import_id = ? ORDER BY arrival_at', [$ivena->getId()]);

        return array_map(static function (array $row): array {
            unset($row['id']);
            unset($row['public_id']);
            foreach ($row as $column => $value) {
                if (\is_resource($value)) {
                    $row[$column] = stream_get_contents($value);
                }
            }

            return $row;
        }, $rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function writeAgain(array $rows): void
    {
        foreach ($rows as $row) {
            // A run writes new rows, each with a public id of its own.
            $row['public_id'] = Uuid::v4()->toRfc4122();
            $types = array_map(static fn (mixed $value): string => \is_bool($value) ? 'boolean' : (\is_int($value) ? 'integer' : 'string'), $row);
            $types['case_id_hash'] = 'binary';
            $this->connection()->insert('allocation', $row, $types);
        }
    }

    /**
     * @return list<int> the import's allocation ids, ordered by arrival and id
     */
    private function allocationIds(Import $ivena): array
    {
        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM allocation WHERE import_id = ? ORDER BY arrival_at, id', [$ivena->getId()]));
    }

    /**
     * @return array{restored: int, dropped: int, ambiguous: int}
     */
    private function counts(Import $ivena): array
    {
        $report = $this->report($ivena);
        self::assertNotNull($report);
        self::assertNotNull($report['restoredAt']);

        return ['restored' => $report['restored'], 'dropped' => $report['dropped'], 'ambiguous' => $report['ambiguous']];
    }

    /**
     * @return array{restoredAt: ?\DateTimeImmutable, restored: int, dropped: int, ambiguous: int, validationRestored: int, validationDropped: int, validationAmbiguous: int, replacedVisits: int}|null
     */
    private function report(Import $ivena): ?array
    {
        $query = self::getContainer()->get(MatchCarryOverReportQuery::class);
        self::assertInstanceOf(MatchCarryOverReportQuery::class, $query);

        return $query->forImport((int) $ivena->getId());
    }

    private function decide(Allocation $allocation, int $encounterId, MatchStatus $decision, User $decider): void
    {
        $match = $this->encounterEntityManager()->getRepository(EncounterMatch::class)->findOneBy(['allocation' => $allocation->getId(), 'encounter' => $encounterId]);
        self::assertInstanceOf(EncounterMatch::class, $match);
        $user = $this->encounterEntityManager()->find(User::class, $decider->getId());
        self::assertInstanceOf(User::class, $user);
        $match->decide($decision, $user, new \DateTimeImmutable(self::DECIDED_AT));
        $this->encounterEntityManager()->flush();
        EffectiveAssignments::syncFromMatches($this->connection());
        $this->encounterEntityManager()->clear();
    }

    /**
     * @return array{id: int, other: int}
     */
    private function arrangeSample(Import $ivena, int $v1, int $v2, int $v3, int $decider): array
    {
        $hospital = $this->hospitalOf($ivena);
        $a4 = $this->allocationAt($hospital, $ivena, '16:00');
        $other = $this->allocationAt($hospital, $this->encounterImport($hospital, 'IVENA other', ImportType::ALLOCATION), '08:00');
        [, $a2, $a3] = $this->allocationIds($ivena);
        $em = $this->encounterEntityManager();
        $user = $em->find(User::class, $decider);
        self::assertInstanceOf(User::class, $user);
        $hospitalReference = $em->getReference(\App\Allocation\Domain\Entity\Hospital::class, (int) $hospital->getId());
        self::assertNotNull($hospitalReference);
        $sample = new MatchValidationSample($hospitalReference, new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-31'), 20, 1, '1.2.0', [0.5, 0.7, 0.9, 0.99], [], $user, new \DateTimeImmutable('2026-11-13 09:00:00'));
        $em->persist($sample);
        $allocation = static fn (int $id): Allocation => $em->getReference(Allocation::class, $id) ?? throw new \LogicException();
        $encounter = static fn (int $id): \App\Encounter\Domain\Entity\Encounter => $em->getReference(\App\Encounter\Domain\Entity\Encounter::class, $id) ?? throw new \LogicException();

        $items = [
            new MatchValidationItem($sample, 1, ValidationStratum::Automatic, $allocation($a3), $encounter($v3), '0.90–0.99', MatchStatus::AutoAccepted, 0.9697, 9, 1, '1.2.0'),
            new MatchValidationItem($sample, 2, ValidationStratum::UnlinkedAllocation, $allocation((int) $a4->getId()), null),
            new MatchValidationItem($sample, 3, ValidationStratum::Automatic, $allocation($a2), $encounter($v2), '0.90–0.99', MatchStatus::AutoAccepted, 0.9697, 9, 1, '1.2.0'),
            new MatchValidationItem($sample, 4, ValidationStratum::Automatic, $allocation((int) $other->getId()), $encounter($v1), '0.90–0.99', MatchStatus::AutoAccepted, 0.9697, 9, 1, '1.2.0'),
        ];
        $items[0]->record(ValidationVerdict::Correct, $user, new \DateTimeImmutable('2026-11-13 10:00:00'));
        $items[1]->record(ValidationVerdict::NoPartner, $user, new \DateTimeImmutable('2026-11-13 10:05:00'));
        $items[2]->carryOver(null, null, null, null, null);
        $items[3]->record(ValidationVerdict::Wrong, $user, new \DateTimeImmutable('2026-11-13 10:10:00'));
        foreach ($items as $item) {
            $em->persist($item);
        }
        $em->flush();
        $id = (int) $sample->getId();
        $em->clear();

        return ['id' => $id, 'other' => (int) $other->getId()];
    }

    /**
     * @return list<string> "position stratum allocation-encounter verdict decider decided_at decisive=…" by position
     */
    private function validationRows(int $sampleId): array
    {
        $rows = $this->connection()->fetchAllAssociative(
            'SELECT position, stratum, allocation_id, encounter_id, verdict, decided_by_id, decided_at, plausibility_decisive FROM encounter_validation_item WHERE sample_id = ? ORDER BY position',
            [$sampleId],
        );

        return array_map(static fn (array $row): string => sprintf(
            '%d %s %s-%s %s %s %s decisive=%s',
            $row['position'],
            $row['stratum'],
            $row['allocation_id'] ?? '',
            $row['encounter_id'] ?? '',
            $row['verdict'] ?? '-',
            $row['decided_by_id'] ?? '-',
            $row['decided_at'] ?? '-',
            null === $row['plausibility_decisive'] ? '-' : (int) $row['plausibility_decisive'],
        ), $rows);
    }

    /**
     * @return array{0: int, 1: int, 2: int} restored, dropped, ambiguous validation items
     */
    private function validationCounts(Import $ivena): array
    {
        $report = $this->report($ivena);
        self::assertNotNull($report);

        return [$report['validationRestored'], $report['validationDropped'], $report['validationAmbiguous']];
    }

    private function insertDecision(int $allocationId, int $encounterId, MatchStatus $decision): void
    {
        $this->connection()->executeStatement(
            "INSERT INTO encounter_match (hospital_id, allocation_id, encounter_id, status, conflict, contributions, time_anchor, time_difference_minutes, decided_at, created_at, plausibility_decisive)
             SELECT hospital_id, ?, id, ?, false, '{}', 'admission', 2, '2026-11-15 10:00:00', '2026-11-15 10:00:00', false FROM encounter WHERE id = ?",
            [$allocationId, $decision->value, $encounterId],
        );
        EffectiveAssignments::syncFromMatches($this->connection());
    }

    private function match(int $allocationId, int $encounterId): EncounterMatch
    {
        $this->encounterEntityManager()->clear();
        $match = $this->encounterEntityManager()->getRepository(EncounterMatch::class)->findOneBy(['allocation' => $allocationId, 'encounter' => $encounterId]);
        self::assertInstanceOf(EncounterMatch::class, $match);

        return $match;
    }

    private function decisionsOf(int $allocationId): int
    {
        return (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM encounter_match WHERE allocation_id = ? AND status IN ('confirmed', 'rejected')", [$allocationId]);
    }

    /**
     * @param list<int> $encounterIds
     *
     * @return array<int, int|null> effective allocation of each encounter
     */
    private function assignments(array $encounterIds): array
    {
        $assignments = [];
        foreach ($encounterIds as $encounterId) {
            $allocationId = $this->connection()->fetchOne('SELECT allocation_id FROM encounter WHERE id = ?', [$encounterId]);
            $assignments[$encounterId] = null === $allocationId ? null : (int) $allocationId;
        }

        return $assignments;
    }

    private function assignedBy(int $encounterId): ?int
    {
        $userId = $this->connection()->fetchOne('SELECT allocation_assigned_by_id FROM encounter WHERE id = ?', [$encounterId]);

        return null === $userId ? null : (int) $userId;
    }

    private function auditedInserts(): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE intent = ? AND entity_class = ? AND action = ?',
            [MatchDecisionRestorer::INTENT_CARRIED_OVER, EncounterMatch::class, 'create'],
        );
    }

    private function hospitalOf(Import $ivena): \App\Allocation\Domain\Entity\Hospital
    {
        $hospital = $ivena->getHospital();
        self::assertNotNull($hospital);

        return $hospital;
    }

    private function section(bool $mayReview): MatchCarryOverImportSection
    {
        $authorization = $this->createStub(AuthorizationCheckerInterface::class);
        $authorization->method('isGranted')->willReturn($mayReview);
        $query = self::getContainer()->get(MatchCarryOverReportQuery::class);
        self::assertInstanceOf(MatchCarryOverReportQuery::class, $query);

        return new MatchCarryOverImportSection($query, $authorization);
    }

    private function deletionService(): ImportDeletionService
    {
        $service = self::getContainer()->get(ImportDeletionService::class);
        self::assertInstanceOf(ImportDeletionService::class, $service);

        return $service;
    }

    private function connection(): \Doctrine\DBAL\Connection
    {
        return $this->encounterEntityManager()->getConnection();
    }

    private function dispatch(object $event): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->dispatch($event);
    }
}
