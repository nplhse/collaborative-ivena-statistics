<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Support;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\Encounter;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use App\Tests\Support\Encounter\EncounterAllocationFixtures;
use Cois\Plugin\EdVisit\Application\Matching\MatchRunResult;
use Cois\Plugin\EdVisit\Application\Matching\MatchScope;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterMatch;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Entity\Triage;
use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\MatchStatus;
use Cois\Plugin\EdVisit\Infrastructure\Matching\EncounterMatcher;

/**
 * Hand-checkable allocations and visits for matcher DB tests on 12 October 2026. Defaults as in the unit
 * tests: female, 70 years, ambulance, no physician, no work accident (9 points at the arrival time).
 * Needs EncounterDataFixtures, a booted kernel and Foundry's PHPUnit extension.
 */
trait MatchingDataFixtures
{
    use EdVisitDataFixtures;
    use EncounterAllocationFixtures;

    /**
     * Visit with ED admission at $admission (or only a first assessment contact at $assessment).
     */
    private function visitAt(Hospital $hospital, Import $import, ?string $admission, ?string $assessment = null, Gender $gender = Gender::Female, int $age = 70, ArrivalMode $mode = ArrivalMode::Ambulance, ?string $diagram = null): int
    {
        $at = static fn (?string $time): ?\DateTimeImmutable => null === $time ? null : new \DateTimeImmutable('2026-10-12 '.$time);
        $id = $this->encounterRepository()->insertIfNewReturningId(new EdVisit(
            hospital: $hospital,
            import: $import,
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|'.$admission.'|'.$assessment.'|'.$gender->value.$age.'|'.$mode->value),
            caseKey: hash('sha256', 'case|'.$admission.'|'.$assessment.'|'.$gender->value.$age),
            age: $age,
            gender: $gender,
            times: new EncounterTimes(edAdmissionAt: $at($admission), firstAssessmentContactAt: $at($assessment)),
            arrivalMode: $mode,
            triage: new Triage(diagram: $diagram),
        ));
        self::assertNotNull($id);

        return $id;
    }

    private function matchDay(Hospital $hospital, string $day = '2026-10-12'): MatchRunResult
    {
        $matcher = self::getContainer()->get(EncounterMatcher::class);
        self::assertInstanceOf(EncounterMatcher::class, $matcher);

        return $matcher->run(new MatchScope((int) $hospital->getId(), [$day]));
    }

    /**
     * Rows of the hospital as "allocationId-encounterId status score [conflict]", ordered by pair.
     *
     * @return list<string>
     */
    private function matchRows(Hospital $hospital): array
    {
        /** @var list<array{allocation_id: int, encounter_id: int, status: string, score: ?float, conflict: bool}> $rows */
        $rows = $this->encounterEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT allocation_id, encounter_id, status, score, conflict FROM encounter_match WHERE hospital_id = ? ORDER BY allocation_id, encounter_id',
            [$hospital->getId()],
        );

        return array_map(static fn (array $row): string => sprintf(
            '%d-%d %s %s%s',
            $row['allocation_id'],
            $row['encounter_id'],
            $row['status'],
            null === $row['score'] ? '-' : number_format((float) $row['score'], 4, '.', ''),
            $row['conflict'] ? ' conflict' : '',
        ), $rows);
    }

    /**
     * Effective (auto-accepted) link of the visit with the allocation. Create the allocation
     * (allocationAt()) before an import run clears the entity manager.
     */
    private function linkVisit(int $allocationId, int $encounterId): void
    {
        $em = $this->encounterEntityManager();
        $encounter = $em->find(Encounter::class, $encounterId);
        self::assertInstanceOf(Encounter::class, $encounter);
        $allocation = $em->find(Allocation::class, $allocationId);
        self::assertInstanceOf(Allocation::class, $allocation);

        $em->persist(new EncounterMatch($allocation, $encounter, MatchStatus::AutoAccepted, AnchorSource::Assessment, 7, new \DateTimeImmutable('2026-10-12 09:00'), 0.9697, 9, ['time' => 4, 'gender' => 2, 'age' => 2, 'arrival_route' => 1], 1, '1.0.0'));
        $em->flush();
        EffectiveAssignments::syncFromMatches($em->getConnection());
    }

    /**
     * @return list<array{allocation_id: int, encounter_id: int, status: string}>
     */
    private function links(): array
    {
        /** @var list<array{allocation_id: int, encounter_id: int, status: string}> $rows */
        $rows = $this->encounterEntityManager()->getConnection()->fetchAllAssociative('SELECT allocation_id, encounter_id, status FROM encounter_match ORDER BY id');

        return $rows;
    }
}
