<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Support;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Domain\Enum\EncounterInsertOutcome;
use Cois\Plugin\EdVisit\Infrastructure\Repository\EncounterRepository;

/**
 * ED visits written through the plugin's repository, for the plugin tests. Moved from the core
 * EncounterDataFixtures (#2714). Needs EncounterDataFixtures and a booted kernel.
 */
trait EdVisitDataFixtures
{
    /**
     * Visit on $day at 08:15, anchored on the first assessment contact.
     */
    private function visitOn(Hospital $hospital, Import $import, string $day, int $keyGeneration = 1): EdVisit
    {
        return new EdVisit(
            hospital: $hospital,
            import: $import,
            keyGeneration: $keyGeneration,
            visitFingerprint: self::fingerprintFor($day),
            caseKey: hash('sha256', 'case|'.$day),
            age: 54,
            gender: Gender::Female,
            times: new EncounterTimes(firstAssessmentContactAt: new \DateTimeImmutable($day.' 08:15')),
        );
    }

    /**
     * Inserts one visit per day and returns the outcome per day.
     *
     * @param list<string> $days
     *
     * @return array<string, EncounterInsertOutcome>
     */
    private function importVisits(Hospital $hospital, Import $import, array $days): array
    {
        $outcomes = [];
        foreach ($days as $day) {
            $outcomes[$day] = $this->encounterRepository()->insertIfNew($this->visitOn($hospital, $import, $day));
        }

        return $outcomes;
    }

    /**
     * Visit days per owning import name, ordered by day.
     *
     * @return array<string, list<string>>
     */
    private function visitDaysByImport(Hospital $hospital): array
    {
        $rows = $this->encounterEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT i.name, e.anchor_at FROM encounter e JOIN ed_visit v ON v.encounter_id = e.id JOIN import i ON i.id = v.import_id WHERE e.hospital_id = ? ORDER BY e.anchor_at',
            [$hospital->getId()],
        );

        $days = [];
        foreach ($rows as $row) {
            $days[(string) $row['name']][] = substr((string) $row['anchor_at'], 0, 10);
        }

        ksort($days);

        return $days;
    }

    private static function fingerprintFor(string $day): string
    {
        return hash('sha256', 'visit|'.$day);
    }

    private function encounterRepository(): EncounterRepository
    {
        $repository = self::getContainer()->get(EncounterRepository::class);
        self::assertInstanceOf(EncounterRepository::class, $repository);

        return $repository;
    }
}
