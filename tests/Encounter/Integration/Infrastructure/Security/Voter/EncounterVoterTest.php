<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Security\Voter;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Security\Voter\EncounterVoter;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Access matrix of ADR 028. Each case names the user's relation to the hospital explicitly.
 * Administrators hold every grant action implicitly and may change the key. Grants per plugin: ADR 059, #2900.
 */
#[ResetDatabase]
final class EncounterVoterTest extends KernelTestCase
{
    use EncounterTestFixtures;

    private EncounterVoter $voter;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->voter = self::getContainer()->get(EncounterVoter::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function caseLevelAttributes(): iterable
    {
        yield 'view cases' => [EncounterAttribute::VIEW_CASES];
        yield 'review' => [EncounterAttribute::REVIEW];
        yield 'upload' => [EncounterAttribute::UPLOAD];
        yield 'view source file' => [EncounterAttribute::VIEW_SOURCE_FILE];
        yield 'download source file' => [EncounterAttribute::DOWNLOAD_SOURCE_FILE];
        yield 'aggregates' => [EncounterAttribute::VIEW_AGGREGATES];
    }

    #[DataProvider('caseLevelAttributes')]
    public function testOwnerWithoutGrantIsDenied(string $attribute): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($owner, $hospital, $attribute));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminAttributes(): iterable
    {
        yield from self::caseLevelAttributes();
        yield 'reprocess source file' => [EncounterAttribute::REPROCESS_SOURCE_FILE];
        yield 'delete import' => [EncounterAttribute::DELETE_IMPORT];
        yield 'manage grants' => [EncounterAttribute::MANAGE_GRANTS];
    }

    #[DataProvider('adminAttributes')]
    public function testAdminIsGrantedWithoutStoredGrant(string $attribute): void
    {
        $hospital = $this->hospital($this->user());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->admin(), $hospital, $attribute));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function impersonations(): iterable
    {
        yield 'owner without grant' => ['owner', EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_DENIED];
        yield 'member with view cases' => ['member', EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_GRANTED];
        yield 'member, action outside the grant' => ['member', EncounterAttribute::DOWNLOAD_SOURCE_FILE, VoterInterface::ACCESS_DENIED];
    }

    #[DataProvider('impersonations')]
    public function testImpersonatingAdminHasOnlyTheImpersonatedUsersRights(string $impersonated, string $attribute, int $expected): void
    {
        $users = ['owner' => $this->user(), 'member' => $this->user()];
        $hospital = $this->hospital($users['owner']);
        $this->hospitalGrant($hospital, $users['member']);
        $this->encounterGrant($hospital, $users['member'], [EncounterGrantAction::ViewCases]);

        $vote = $this->voteAs($users[$impersonated], $this->admin(), $hospital, $attribute);

        self::assertSame($expected, $vote);
    }

    #[DataProvider('caseLevelAttributes')]
    public function testHospitalGrantWithoutEncounterGrantIsDenied(string $attribute): void
    {
        $hospital = $this->hospital($this->user());
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($member, $hospital, $attribute));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function hospitalsOfAViewCasesGrant(): iterable
    {
        yield 'hospital A with the grant' => ['A', VoterInterface::ACCESS_GRANTED];
        yield 'hospital B without grant' => ['B', VoterInterface::ACCESS_DENIED];
    }

    #[DataProvider('hospitalsOfAViewCasesGrant')]
    public function testViewCasesOnHospitalADoesNotOpenHospitalB(string $hospital, int $expected): void
    {
        $hospitals = ['A' => $this->hospital($this->user()), 'B' => $this->hospital($this->user())];
        $member = $this->user();
        $this->hospitalGrant($hospitals['A'], $member);
        $this->encounterGrant($hospitals['A'], $member, [EncounterGrantAction::ViewCases]);

        $vote = $this->vote($member, $hospitals[$hospital], EncounterAttribute::VIEW_CASES);

        self::assertSame($expected, $vote);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function attributesOfAGrantWithoutBetaRole(): iterable
    {
        yield 'view cases' => [EncounterAttribute::VIEW_CASES];
        yield 'upload' => [EncounterAttribute::UPLOAD];
    }

    #[DataProvider('attributesOfAGrantWithoutBetaRole')]
    public function testGrantWithoutBetaRoleIsDenied(string $attribute): void
    {
        $hospital = $this->hospital($this->user());
        $member = $this->user(['ROLE_USER', 'ROLE_PARTICIPANT']);
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases, EncounterGrantAction::Upload]);

        $vote = $this->vote($member, $hospital, $attribute);

        self::assertSame(VoterInterface::ACCESS_DENIED, $vote);
    }

    /**
     * What a member (hospital grant VIEW) may do with the given encounter grant actions.
     *
     * @return iterable<string, array{list<EncounterGrantAction>, string, int}>
     */
    public static function grantMatrix(): iterable
    {
        $review = [EncounterGrantAction::Review];
        yield 'review: review' => [$review, EncounterAttribute::REVIEW, VoterInterface::ACCESS_GRANTED];
        yield 'review: view cases' => [$review, EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_GRANTED];
        yield 'review: upload' => [$review, EncounterAttribute::UPLOAD, VoterInterface::ACCESS_DENIED];

        $upload = [EncounterGrantAction::Upload];
        yield 'upload: upload' => [$upload, EncounterAttribute::UPLOAD, VoterInterface::ACCESS_GRANTED];
        yield 'upload: download source file' => [$upload, EncounterAttribute::DOWNLOAD_SOURCE_FILE, VoterInterface::ACCESS_GRANTED];
        yield 'upload: reprocess source file' => [$upload, EncounterAttribute::REPROCESS_SOURCE_FILE, VoterInterface::ACCESS_GRANTED];
        yield 'upload: delete import' => [$upload, EncounterAttribute::DELETE_IMPORT, VoterInterface::ACCESS_GRANTED];
        yield 'upload: view cases' => [$upload, EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_DENIED];
        yield 'upload: change key' => [$upload, EncounterAttribute::CHANGE_KEY, VoterInterface::ACCESS_DENIED];

        $viewCases = [EncounterGrantAction::ViewCases];
        yield 'view cases: reprocess source file' => [$viewCases, EncounterAttribute::REPROCESS_SOURCE_FILE, VoterInterface::ACCESS_DENIED];
        yield 'view cases: delete import' => [$viewCases, EncounterAttribute::DELETE_IMPORT, VoterInterface::ACCESS_DENIED];

        $all = EncounterGrantAction::cases();
        yield 'all actions: change key' => [$all, EncounterAttribute::CHANGE_KEY, VoterInterface::ACCESS_DENIED];
        yield 'all actions: manage grants' => [$all, EncounterAttribute::MANAGE_GRANTS, VoterInterface::ACCESS_DENIED];
    }

    /**
     * @param list<EncounterGrantAction> $actions
     */
    #[DataProvider('grantMatrix')]
    public function testAGrantAllowsItsActionsOnly(array $actions, string $attribute, int $expected): void
    {
        $hospital = $this->hospital($this->user());
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, $actions);

        $vote = $this->vote($member, $hospital, $attribute);

        self::assertSame($expected, $vote);
    }

    public function testAdminMayChangeKeyWithoutGrantOrOwnership(): void
    {
        $hospital = $this->hospital($this->user());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->admin(), $hospital, EncounterAttribute::CHANGE_KEY));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function ownerRoles(): iterable
    {
        yield 'owner with beta role' => [['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'], VoterInterface::ACCESS_GRANTED];
        yield 'owner without beta role' => [['ROLE_USER', 'ROLE_PARTICIPANT'], VoterInterface::ACCESS_DENIED];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('ownerRoles')]
    public function testOwnerWithBetaRoleMayChangeKey(array $roles, int $expected): void
    {
        $owner = $this->user($roles);
        $hospital = $this->hospital($owner);

        $vote = $this->vote($owner, $hospital, EncounterAttribute::CHANGE_KEY);

        self::assertSame($expected, $vote);
    }

    public function testOwnerWithoutGrantMayNotDeleteImports(): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($owner, $hospital, EncounterAttribute::DELETE_IMPORT));
    }

    /**
     * Both hold the encounter grant UPLOAD; the member's hospital grant has VIEW only, no STATISTICS. Owners hold
     * every hospital permission (ADR 002), so for them the encounter grant is the deciding part.
     *
     * @return iterable<string, array{string, int}>
     */
    public static function aggregateViewers(): iterable
    {
        yield 'member without statistics permission' => ['member', VoterInterface::ACCESS_DENIED];
        yield 'owner' => ['owner', VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('aggregateViewers')]
    public function testAggregatesNeedAnyGrantAndStatisticsPermission(string $viewer, int $expected): void
    {
        $users = ['owner' => $this->user(), 'member' => $this->user()];
        $hospital = $this->hospital($users['owner']);
        $this->hospitalGrant($hospital, $users['member']);
        $this->encounterGrant($hospital, $users['member'], [EncounterGrantAction::Upload]);
        $this->encounterGrant($hospital, $users['owner'], [EncounterGrantAction::Upload]);

        $vote = $this->vote($users[$viewer], $hospital, EncounterAttribute::VIEW_AGGREGATES);

        self::assertSame($expected, $vote);
    }

    /**
     * The member holds every grant action (denied: see grantMatrix).
     *
     * @return iterable<string, array{string}>
     */
    public static function grantManagers(): iterable
    {
        yield 'owner' => ['owner'];
        yield 'admin' => ['admin'];
    }

    #[DataProvider('grantManagers')]
    public function testGrantManagementIsForOwnersAndAdmins(string $manager): void
    {
        $users = ['owner' => $this->user(), 'admin' => $this->admin()];
        $hospital = $this->hospital($users['owner']);

        $vote = $this->vote($users[$manager], $hospital, EncounterAttribute::MANAGE_GRANTS);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote);
    }

    public function testUnrelatedAttributesAreAbstained(): void
    {
        $hospital = $this->hospital($this->user());

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->vote($this->admin(), $hospital, 'EDIT'));
    }

    /**
     * @return iterable<string, array{string|null, string|null, int}>
     */
    public static function pluginGrants(): iterable
    {
        yield 'grant for all plugins, check for one plugin' => [null, 'ed_visit', VoterInterface::ACCESS_GRANTED];
        yield 'grant for the plugin, check for the plugin' => ['ed_visit', 'ed_visit', VoterInterface::ACCESS_GRANTED];
        yield 'grant for another plugin, check for the plugin' => ['inpatient_stay', 'ed_visit', VoterInterface::ACCESS_DENIED];
        yield 'grant for one plugin, check without plugin' => ['inpatient_stay', null, VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('pluginGrants')]
    public function testAGrantCountsForAllPluginsOrForItsPlugin(?string $grantedPlugin, ?string $checkedPlugin, int $expected): void
    {
        $hospital = $this->hospital($this->user());
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases], $grantedPlugin);

        $subject = null === $checkedPlugin ? $hospital : new EncounterGrantSubject($hospital, $checkedPlugin);

        self::assertSame($expected, $this->vote($member, $subject, EncounterAttribute::VIEW_CASES));
    }

    /**
     * @return iterable<string, array{string, string, int}>
     */
    public static function combinedGrants(): iterable
    {
        yield 'upload from the plugin grant' => ['ed_visit', EncounterAttribute::UPLOAD, VoterInterface::ACCESS_GRANTED];
        yield 'view cases from the grant for all plugins' => ['ed_visit', EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_GRANTED];
        yield 'upload is not granted for another plugin' => ['inpatient_stay', EncounterAttribute::UPLOAD, VoterInterface::ACCESS_DENIED];
        yield 'view cases for another plugin from the grant for all plugins' => ['inpatient_stay', EncounterAttribute::VIEW_CASES, VoterInterface::ACCESS_GRANTED];
    }

    #[DataProvider('combinedGrants')]
    public function testTheActionsOfTheGrantForAllPluginsAndOfThePluginGrantAddUp(string $plugin, string $attribute, int $expected): void
    {
        $hospital = $this->hospital($this->user());
        $member = $this->user();
        $this->hospitalGrant($hospital, $member);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::ViewCases]);
        $this->encounterGrant($hospital, $member, [EncounterGrantAction::Upload], 'ed_visit');

        self::assertSame($expected, $this->vote($member, new EncounterGrantSubject($hospital, $plugin), $attribute));
    }

    public function testAggregatesOfAPluginNeedAGrantThatAppliesToThePlugin(): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);
        $this->encounterGrant($hospital, $owner, [EncounterGrantAction::Upload], 'inpatient_stay');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($owner, new EncounterGrantSubject($hospital, 'inpatient_stay'), EncounterAttribute::VIEW_AGGREGATES));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($owner, new EncounterGrantSubject($hospital, 'ed_visit'), EncounterAttribute::VIEW_AGGREGATES));
    }

    public function testHospitalWideAttributesIgnoreThePlugin(): void
    {
        $owner = $this->user();
        $hospital = $this->hospital($owner);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($owner, new EncounterGrantSubject($hospital, 'ed_visit'), EncounterAttribute::MANAGE_GRANTS));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($owner, new EncounterGrantSubject($hospital, 'ed_visit'), EncounterAttribute::CHANGE_KEY));
    }

    public function testAdminIsGrantedForEveryPluginWithoutStoredGrant(): void
    {
        $hospital = $this->hospital($this->user());

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->admin(), new EncounterGrantSubject($hospital, 'ed_visit'), EncounterAttribute::REVIEW));
    }

    private function vote(User $user, Hospital|EncounterGrantSubject $hospital, string $attribute): int
    {
        return $this->voter->vote(new UsernamePasswordToken($user, 'main', $user->getRoles()), $hospital, [$attribute]);
    }

    private function voteAs(User $impersonated, User $admin, Hospital $hospital, string $attribute): int
    {
        $original = new UsernamePasswordToken($admin, 'main', $admin->getRoles());
        $token = new SwitchUserToken($impersonated, 'main', $impersonated->getRoles(), $original);

        return $this->voter->vote($token, $hospital, [$attribute]);
    }
}
