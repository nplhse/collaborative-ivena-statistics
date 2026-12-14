<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Assignment;

use App\Encounter\Contract\Assignment\AssignmentCandidate;
use App\Encounter\Contract\Assignment\AssignmentResult;
use App\Encounter\Contract\Assignment\CandidateReason;
use App\Encounter\Infrastructure\Assignment\PendingAssignmentRows;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The guard of PendingAssignmentRows (#1307); its reads and writes are covered through AssignmentRetrierTest and
 * AssignmentDeciderTest. The guard fails before any SQL, so no rows are needed.
 */
final class PendingAssignmentRowsTest extends KernelTestCase
{
    public function testAnAssignedResultIsNeverStoredAsPending(): void
    {
        self::bootKernel();
        $rows = self::getContainer()->get(PendingAssignmentRows::class);
        self::assertInstanceOf(PendingAssignmentRows::class, $rows);

        $this->expectException(\LogicException::class);

        $rows->reopen(1, AssignmentResult::assigned(new AssignmentCandidate(7, CandidateReason::CaseKey)));
    }
}
