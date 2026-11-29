<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\Application;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Statistics\Application\Cohort\HospitalCohortKey;
use App\Statistics\Application\Cohort\HospitalCohortResolver;
use App\Statistics\Application\Contract\HospitalAccessInterface;
use App\Statistics\Application\Contract\ScopeCasesPerHospitalReaderInterface;
use App\Statistics\Application\ScopeChoiceEligibility;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * Cases of the last 12 months (hospital: cases):
 *   state 1: 10: 40, 11: 30, 12: 30           → 3 foreign, largest 40 % → shown
 *   state 2: 20: 90, 21: 5, 22: 5             → largest 90 % → withheld, unless the viewer owns 20 (21 and 22 remain:
 *                                                 3 contributing, 2 foreign, largest 50 %) → shown
 *   dispatch area 7: 10: 50, 11: 50           → 2 hospitals → withheld
 *   cohort urban/basic (codes 1/1): 10: 20, 11: 20, 12: 20 → shown; rural/full (3/3): 20: 10 → withheld
 *   state 99: no cases in the window → not blocked
 */
final class ScopeChoiceEligibilityTest extends TestCase
{
    public function testViewerWithoutOwnHospitalsOnlyGetsScopesThatPassTheRule(): void
    {
        $eligibility = $this->eligibility(admin: false, ownHospitalIds: []);
        $viewer = new User();

        self::assertSame(
            [[2], [7], true, false, true],
            [
                $eligibility->blockedStateIds($viewer),
                $eligibility->blockedDispatchAreaIds($viewer),
                $eligibility->allowsCohort($viewer, new HospitalCohortKey(HospitalLocation::URBAN, HospitalTier::BASIC)),
                $eligibility->allowsCohort($viewer, new HospitalCohortKey(HospitalLocation::RURAL, HospitalTier::FULL)),
                // No cases in the window: not blocked.
                $eligibility->allowsState($viewer, 99),
            ],
        );
    }

    public function testTheViewersOwnDominantHospitalIsLeftOut(): void
    {
        $eligibility = $this->eligibility(admin: false, ownHospitalIds: [20]);

        self::assertSame([], $eligibility->blockedStateIds(new User()));
    }

    public function testAnonymousViewersAreRestrictedToo(): void
    {
        $eligibility = $this->eligibility(admin: false, ownHospitalIds: []);

        self::assertSame([false, true], [$eligibility->allowsState(null, 2), $eligibility->allowsState(null, 1)]);
    }

    public function testAdministratorsAreNotRestricted(): void
    {
        $eligibility = $this->eligibility(admin: true, ownHospitalIds: []);
        $viewer = new User();

        self::assertSame(
            [[], true, true],
            [
                $eligibility->blockedStateIds($viewer),
                $eligibility->allowsDispatchArea($viewer, 7),
                $eligibility->allowsCohort($viewer, new HospitalCohortKey(HospitalLocation::RURAL, HospitalTier::FULL)),
            ],
        );
    }

    /**
     * @param list<int> $ownHospitalIds
     */
    private function eligibility(bool $admin, array $ownHospitalIds): ScopeChoiceEligibility
    {
        $reader = new class implements ScopeCasesPerHospitalReaderInterface {
            #[\Override]
            public function byState(\DateTimeImmutable $from): array
            {
                return [1 => [10 => 40, 11 => 30, 12 => 30], 2 => [20 => 90, 21 => 5, 22 => 5]];
            }

            #[\Override]
            public function byDispatchArea(\DateTimeImmutable $from): array
            {
                return [7 => [10 => 50, 11 => 50]];
            }

            #[\Override]
            public function byLocationAndTier(\DateTimeImmutable $from): array
            {
                return [
                    ['location' => 1, 'tier' => 1, 'hospital' => 10, 'cases' => 20],
                    ['location' => 1, 'tier' => 1, 'hospital' => 11, 'cases' => 20],
                    ['location' => 1, 'tier' => 1, 'hospital' => 12, 'cases' => 20],
                    ['location' => 3, 'tier' => 3, 'hospital' => 20, 'cases' => 10],
                ];
            }
        };

        $access = $this->createStub(HospitalAccessInterface::class);
        $access->method('isAdminHospitalScopeUser')->willReturn($admin);
        $access->method('accessibleHospitalIds')->willReturn($ownHospitalIds);

        return new ScopeChoiceEligibility($reader, $access, new HospitalCohortResolver());
    }
}
