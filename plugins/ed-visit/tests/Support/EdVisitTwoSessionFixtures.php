<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Support;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\Gender;
use App\Import\Domain\Entity\Import;
use Cois\Plugin\EdVisit\Domain\Entity\EdVisit;
use Cois\Plugin\EdVisit\Domain\Entity\EncounterTimes;
use Cois\Plugin\EdVisit\Infrastructure\Persistence\EncounterInsertStatement;

/**
 * The ED part of the tests with two database sessions: the visit both sessions write and the production insert
 * statements on the plain `pgsql` session. Moved from the core TwoSessionEncounterFixtures (#2714). Needs
 * TwoSessionEncounterFixtures; call removeEdVisitsOfTwoSessionFixture() before removeTwoSessionFixture().
 */
trait EdVisitTwoSessionFixtures
{
    private function removeEdVisitsOfTwoSessionFixture(): void
    {
        if ($this->setup->isTransactionActive()) {
            $this->setup->rollBack();
        }
        $this->setup->executeStatement('DELETE FROM ed_visit WHERE import_id = ?', [$this->committed()['import']]);
    }

    /**
     * The visit both sessions write: one fingerprint of the committed hospital and import.
     */
    private function raceVisit(): EdVisit
    {
        $em = $this->twoSessionEntityManager();

        return new EdVisit(
            hospital: $em->getReference(Hospital::class, $this->committed()['hospital']),
            import: $em->getReference(Import::class, $this->committed()['import']),
            keyGeneration: 1,
            visitFingerprint: hash('sha256', 'visit|race'),
            caseKey: hash('sha256', 'case|race'),
            age: 70,
            gender: Gender::Male,
            times: new EncounterTimes(edAdmissionAt: new \DateTimeImmutable('2026-10-12 23:58')),
        );
    }

    /**
     * The core writer's insert of the race visit's encounter (#2885) for the plain sessions of the race tests.
     *
     * @return array{string, list<string>} SQL and its values
     */
    private function raceEncounterInsert(): array
    {
        $encounter = $this->raceVisit()->getEncounter();

        return [
            'INSERT INTO encounter (hospital_id, key_generation, case_key, anchor_at, age, gender, created_at) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [(string) $this->committed()['hospital'], (string) $encounter->getKeyGeneration(), $encounter->getCaseKey(), $encounter->getAnchorAt()->format('Y-m-d H:i:s'), (string) $encounter->getAge(), $encounter->getGender()->value, $encounter->getCreatedAt()->format('Y-m-d H:i:s')],
        ];
    }

    /**
     * Sends the statement on the pgsql session without waiting for its result.
     */
    private function sendWithoutWaiting(\PgSql\Connection $session, EncounterInsertStatement $statement): void
    {
        self::assertTrue(pg_send_query_params($session, $this->numberedPlaceholders($statement->sql), $this->databaseValues($statement)));
    }

    private function numberedPlaceholders(string $sql): string
    {
        $position = 0;

        return (string) preg_replace_callback('/\?/', static function () use (&$position): string {
            return '$'.++$position;
        }, $sql);
    }

    /**
     * @return list<string|null>
     */
    private function databaseValues(EncounterInsertStatement $statement): array
    {
        $platform = $this->setup->getDatabasePlatform();
        $values = [];
        foreach ($statement->params as $i => $value) {
            $converted = $statement->types[$i]->convertToDatabaseValue($value, $platform);
            $values[] = match (true) {
                null === $converted => null,
                \is_bool($converted) => $converted ? 't' : 'f',
                \is_scalar($converted) => (string) $converted,
                default => throw new \LogicException('Unexpected database value for parameter '.$i.'.'),
            };
        }

        return $values;
    }
}
