<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\Access;

use App\Allocation\Application\Contracts\HospitalLookupInterface;
use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Application\Contract\EncounterCaseHospitalsReaderInterface;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Domain\Entity\EncounterAccessGrant;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\UI\Access\EncounterAccess;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The encounter access contract for plugin pages: the voter decides on a single hospital, the hospital choice
 * follows the stored grants (VIEW_CASES, also set by REVIEW) that apply to the plugin (#2900) or, for administrators,
 * every hospital with encounters. The case-hospitals stub names hospital n "H<n>" and returns hospital 9 for "every hospital".
 */
final class EncounterAccessTest extends TestCase
{
    private const array BETA = [UserRole::ENCOUNTER_BETA];

    public function testAnUnknownHospitalIsNotAccessible(): void
    {
        $access = $this->access(granted: [EncounterAttribute::VIEW_CASES]);

        $canView = $access->canViewCases(404, 'ed_visit');

        self::assertFalse($canView);
    }

    /**
     * @return iterable<string, array{list<string>, bool}>
     */
    public static function votes(): iterable
    {
        yield 'voter grants view cases' => [[EncounterAttribute::VIEW_CASES], true];
        yield 'voter denies view cases' => [[], false];
    }

    /**
     * @param list<string> $granted
     */
    #[DataProvider('votes')]
    public function testTheVoterDecidesOnAKnownHospital(array $granted, bool $expected): void
    {
        $access = $this->access(granted: $granted, hospital: $this->hospital(1));

        $canView = $access->canViewCases(1, 'ed_visit');

        self::assertSame($expected, $canView);
    }

    public function testWithoutUserNoHospitalIsOffered(): void
    {
        $access = $this->access(granted: [UserRole::ENCOUNTER_BETA, UserRole::ADMIN], user: null);

        $hospitals = $access->hospitalsWithViewCases('ed_visit');

        self::assertSame([], $hospitals);
    }

    public function testWithoutBetaRoleNoHospitalIsOffered(): void
    {
        $user = new User();
        $access = $this->access(granted: [], user: $user, grants: [$this->grant(1, $user, [EncounterGrantAction::ViewCases])]);

        $hospitals = $access->hospitalsWithViewCases('ed_visit');

        self::assertSame([], $hospitals);
    }

    public function testAnAdministratorIsOfferedEveryHospitalWithEncounters(): void
    {
        $access = $this->access(granted: [UserRole::ENCOUNTER_BETA, UserRole::ADMIN], user: new User());

        $hospitals = $access->hospitalsWithViewCases('ed_visit');

        self::assertSame([['id' => 9, 'name' => 'H9']], $hospitals);
    }

    public function testAUserIsOfferedTheHospitalsOfGrantsThatAllowViewingCases(): void
    {
        $user = new User();
        $access = $this->access(granted: self::BETA, user: $user, grants: [
            $this->grant(1, $user, [EncounterGrantAction::ViewCases]),
            $this->grant(2, $user, [EncounterGrantAction::Upload]),
            $this->grant(3, $user, [EncounterGrantAction::Review]),
        ]);

        $hospitals = $access->hospitalsWithViewCases('ed_visit');

        self::assertSame([['id' => 1, 'name' => 'H1'], ['id' => 3, 'name' => 'H3']], $hospitals);
    }

    public function testAUserIsOfferedTheHospitalsOfGrantsThatApplyToThePlugin(): void
    {
        $user = new User();
        $access = $this->access(granted: self::BETA, user: $user, grants: [
            $this->grant(1, $user, [EncounterGrantAction::ViewCases]),
            $this->grant(2, $user, [EncounterGrantAction::ViewCases], 'ed_visit'),
            $this->grant(3, $user, [EncounterGrantAction::ViewCases], 'inpatient_stay'),
            $this->grant(2, $user, [EncounterGrantAction::Review]),
        ]);

        self::assertSame([['id' => 1, 'name' => 'H1'], ['id' => 2, 'name' => 'H2']], $access->hospitalsWithViewCases('ed_visit'));
        self::assertSame([['id' => 1, 'name' => 'H1'], ['id' => 2, 'name' => 'H2'], ['id' => 3, 'name' => 'H3']], $access->hospitalsWithViewCasesOfAnyPlugin());
    }

    /**
     * @param list<string>               $granted attributes the security stub grants; VIEW_CASES only for $hospital
     * @param list<EncounterAccessGrant> $grants  stored grants of the user
     */
    private function access(array $granted, ?Hospital $hospital = null, ?User $user = null, array $grants = []): EncounterAccess
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute, mixed $subject = null): bool => \in_array($attribute, $granted, true)
                && (EncounterAttribute::VIEW_CASES !== $attribute || ($hospital instanceof Hospital && $subject instanceof EncounterGrantSubject
                    && $subject->hospital === $hospital && 'ed_visit' === $subject->pluginKey)),
        );

        $lookup = $this->createStub(HospitalLookupInterface::class);
        $lookup->method('findById')->willReturnCallback(static fn (int $id): ?Hospital => $id === $hospital?->getId() ? $hospital : null);

        $grantRepository = $this->createStub(EncounterAccessGrantRepositoryInterface::class);
        $grantRepository->method('findForUser')->willReturn($grants);

        $caseHospitals = $this->createStub(EncounterCaseHospitalsReaderInterface::class);
        $caseHospitals->method('hospitals')->willReturnCallback(
            static fn (?array $ids): array => array_map(static fn (int $id): array => ['id' => $id, 'name' => 'H'.$id], $ids ?? [9]),
        );

        return new EncounterAccess($security, $lookup, $grantRepository, $caseHospitals);
    }

    private function hospital(int $id): Hospital
    {
        $hospital = new Hospital();
        new \ReflectionProperty(Hospital::class, 'id')->setValue($hospital, $id);

        return $hospital;
    }

    /**
     * @param list<EncounterGrantAction> $actions
     */
    private function grant(int $hospitalId, User $user, array $actions, ?string $pluginKey = null): EncounterAccessGrant
    {
        return new EncounterAccessGrant($this->hospital($hospitalId), $user, $actions, pluginKey: $pluginKey);
    }
}
