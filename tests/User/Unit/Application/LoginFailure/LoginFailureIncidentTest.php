<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\LoginFailure;

use App\User\Application\LoginFailure\LoginFailureIncident;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(LoginFailureIncident::class)]
final class LoginFailureIncidentTest extends TestCase
{
    #[TestWith([4, 0, 0, 0, false])]
    #[TestWith([3, 2, 0, 0, true])]
    #[TestWith([1, 0, 1, 0, true])]
    #[TestWith([1, 0, 0, 1, true])]
    public function testListsIncidentsWithFiveAttemptsOrTheAccountLock(int $failures, int $refused, int $thresholds, int $locks, bool $listed): void
    {
        $incident = $this->incident(failures: $failures, refused: $refused, thresholds: $thresholds, locks: $locks);

        self::assertSame($listed, $incident->isListed());
    }

    #[TestWith([9, 9, false])]
    #[TestWith([10, 1, true])]
    #[TestWith([1, 10, true])]
    public function testFlagsTheSamePatternsAsADay(int $maxIps, int $maxIdentifiers, bool $flagged): void
    {
        $incident = $this->incident(maxIps: $maxIps, maxIdentifiers: $maxIdentifiers);

        self::assertSame($flagged, $incident->isFlagged());
    }

    private function incident(int $failures = 1, int $refused = 0, int $thresholds = 0, int $locks = 0, int $maxIps = 1, int $maxIdentifiers = 1): LoginFailureIncident
    {
        $at = new \DateTimeImmutable('2026-11-26 10:00:00');

        return new LoginFailureIncident(1, $at, $at, $failures, $refused, $thresholds, $locks, 1, 1, $maxIps, $maxIdentifiers);
    }
}
