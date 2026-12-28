<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Integration\Infrastructure;

use App\Tests\Support\Encounter\TwoSessionEncounterFixtures;
use Cois\Plugin\EdVisit\Domain\Enum\EncounterInsertOutcome;
use Cois\Plugin\EdVisit\Infrastructure\Persistence\EncounterInsertStatement;
use Cois\Plugin\EdVisit\Infrastructure\Repository\EncounterRepository;
use Cois\Plugin\EdVisit\Tests\Support\EdVisitTwoSessionFixtures;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Two database sessions insert the same visit at the same time (ADR 029) with the production statements of
 * EncounterRepository::insertIfNew() (core encounter writer and EncounterInsertStatement).
 *
 * Session 1 inserts inside an open transaction. Session 2 sends the same insert asynchronously, so it really runs
 * while session 1 holds the uncommitted row and has to wait for it. After session 1 commits, session 2 inserts
 * nothing.
 */
#[ResetDatabase]
#[RequiresPhpExtension('pgsql')]
final class ConcurrentEncounterInsertTest extends KernelTestCase
{
    use EdVisitTwoSessionFixtures;
    use TwoSessionEncounterFixtures;

    private ?\PgSql\Connection $second = null;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->commitTwoSessionFixture();
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->second instanceof \PgSql\Connection) {
            pg_close($this->second);
            $this->second = null;
        }

        if (null !== $this->ids) {
            $this->removeEdVisitsOfTwoSessionFixture();
        }
        $this->removeTwoSessionFixture();
        parent::tearDown();
    }

    public function testTheWaitingDuplicateInsertsNoVisitAndLeavesNoEncounter(): void
    {
        $this->sessionTwoWaitsForTheUncommittedVisitOfSessionOne();

        $this->setup->commit();
        $result = $this->finishSessionTwo();

        self::assertSame(\PGSQL_TUPLES_OK, pg_result_status($result), (string) pg_result_error($result));
        self::assertSame(0, pg_num_rows($result), 'Session 2 inserted no visit.');
        self::assertSame(1, (int) $this->setup->fetchOne('SELECT COUNT(*) FROM encounter WHERE hospital_id = ?', [$this->committed()['hospital']]), 'The duplicate left no encounter behind.');
    }

    public function testAfterTheRaceTheApplicationSeesTheVisitAsKnown(): void
    {
        $this->sessionTwoWaitsForTheUncommittedVisitOfSessionOne();
        $this->setup->commit();
        $this->finishSessionTwo();

        $outcome = $this->repository()->insertIfNew($this->raceVisit());

        self::assertSame(EncounterInsertOutcome::Duplicate, $outcome);
        self::assertSame(1, $this->repository()->countByImportId($this->committed()['import']));
        self::assertSame(1, (int) $this->twoSessionEntityManager()->getConnection()->fetchOne('SELECT COUNT(*) FROM encounter WHERE hospital_id = ?', [$this->committed()['hospital']]), 'No encounter is left behind either.');
    }

    /**
     * Session 1 (the test's own connection) inserts encounter and visit and keeps its transaction open. Session 2
     * follows EncounterRepository: savepoint, its own encounter, then the visit, sent without waiting; it is
     * blocked by the uncommitted visit of session 1.
     */
    private function sessionTwoWaitsForTheUncommittedVisitOfSessionOne(): void
    {
        $em = $this->twoSessionEntityManager();
        $this->setup->beginTransaction();
        [$encounterSql, $encounterValues] = $this->raceEncounterInsert();
        $firstEncounter = (int) $this->setup->fetchOne($encounterSql, $encounterValues);
        $visit = EncounterInsertStatement::forVisit($em, $this->raceVisit(), $firstEncounter);
        self::assertNotFalse($this->setup->executeQuery($visit->sql, $visit->params, $visit->types)->fetchOne());

        $second = $this->pgsqlConnection();
        $this->second = $second;
        pg_query($second, 'BEGIN');
        pg_query($second, 'SAVEPOINT ed_visit_insert');
        $secondEncounter = (int) pg_fetch_result(pg_query_params($second, $this->numberedPlaceholders($encounterSql), $encounterValues), 0, 0);
        $this->sendWithoutWaiting($second, EncounterInsertStatement::forVisit($em, $this->raceVisit(), $secondEncounter));

        $this->waitUntilBackendWaitsForALock(pg_get_pid($second), 'Session 2 does not wait for the uncommitted visit of session 1.');
    }

    /**
     * Session 2 reads the result of its visit insert and, as EncounterRepository does for a duplicate, rolls back to
     * the savepoint (its own encounter goes) and commits.
     */
    private function finishSessionTwo(): \PgSql\Result
    {
        self::assertInstanceOf(\PgSql\Connection::class, $this->second);
        $result = pg_get_result($this->second);
        self::assertInstanceOf(\PgSql\Result::class, $result);
        pg_query($this->second, 'ROLLBACK TO SAVEPOINT ed_visit_insert');
        pg_query($this->second, 'COMMIT');
        pg_close($this->second);
        $this->second = null;

        return $result;
    }

    private function repository(): EncounterRepository
    {
        $repository = self::getContainer()->get(EncounterRepository::class);
        self::assertInstanceOf(EncounterRepository::class, $repository);

        return $repository;
    }
}
