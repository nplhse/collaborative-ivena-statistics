<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Security\Voter;

use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Security\Voter\EncounterCasesAnywhereVoter;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * VIEW_CASES_IN_ANY_HOSPITAL (ADR 028): the beta role and a grant with VIEW_CASES (also set by REVIEW) for one
 * hospital, or ROLE_ADMIN. With a plugin key as subject, the grant must apply to that plugin (#2900). Each case holds
 * at most one grant, for a hospital the user is a member of.
 */
#[ResetDatabase]
final class EncounterCasesAnywhereVoterTest extends KernelTestCase
{
    use EncounterTestFixtures;

    private const array BETA = ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'];

    private EncounterCasesAnywhereVoter $voter;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $voter = self::getContainer()->get(EncounterCasesAnywhereVoter::class);
        self::assertInstanceOf(EncounterCasesAnywhereVoter::class, $voter);
        $this->voter = $voter;
    }

    /**
     * @return iterable<string, array{list<string>, list<EncounterGrantAction>, int}>
     */
    public static function users(): iterable
    {
        yield 'beta user with view cases' => [self::BETA, [EncounterGrantAction::ViewCases], VoterInterface::ACCESS_GRANTED];
        yield 'beta user with review' => [self::BETA, [EncounterGrantAction::Review], VoterInterface::ACCESS_GRANTED];
        yield 'beta user with upload only' => [self::BETA, [EncounterGrantAction::Upload], VoterInterface::ACCESS_DENIED];
        yield 'beta user without grant' => [self::BETA, [], VoterInterface::ACCESS_DENIED];
        yield 'user without beta role with view cases' => [['ROLE_USER', 'ROLE_PARTICIPANT'], [EncounterGrantAction::ViewCases], VoterInterface::ACCESS_DENIED];
        yield 'admin without grant' => [['ROLE_USER', 'ROLE_ADMIN'], [], VoterInterface::ACCESS_GRANTED];
    }

    /**
     * @param list<string>               $roles
     * @param list<EncounterGrantAction> $actions no grant when empty
     */
    #[DataProvider('users')]
    public function testTheBetaRoleAndAViewCasesGrantOrTheAdminRoleAreNeeded(array $roles, array $actions, int $expected): void
    {
        $user = $this->user($roles);
        $this->grant($user, $actions);

        $vote = $this->voter->vote($this->token($user), null, [EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL]);

        self::assertSame($expected, $vote);
    }

    public function testWithoutUserItIsDenied(): void
    {
        $vote = $this->voter->vote(new NullToken(), null, [EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $vote);
    }

    /**
     * @return iterable<string, array{string|null, string|null, int}>
     */
    public static function plugins(): iterable
    {
        yield 'grant for all plugins, any plugin' => [null, null, VoterInterface::ACCESS_GRANTED];
        yield 'grant for all plugins, one plugin' => [null, 'ed_visit', VoterInterface::ACCESS_GRANTED];
        yield 'grant for the plugin' => ['ed_visit', 'ed_visit', VoterInterface::ACCESS_GRANTED];
        yield 'grant for a plugin, any plugin' => ['ed_visit', null, VoterInterface::ACCESS_GRANTED];
        yield 'grant for another plugin' => ['inpatient_stay', 'ed_visit', VoterInterface::ACCESS_DENIED];
    }

    #[DataProvider('plugins')]
    public function testWithAPluginKeyTheGrantMustApplyToThePlugin(?string $grantPlugin, ?string $subject, int $expected): void
    {
        $user = $this->user(self::BETA);
        $hospital = $this->hospital($this->user());
        $this->hospitalGrant($hospital, $user);
        $this->encounterGrant($hospital, $user, [EncounterGrantAction::ViewCases], $grantPlugin);

        $vote = $this->voter->vote($this->token($user), $subject, [EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL]);

        self::assertSame($expected, $vote);
    }

    public function testASubjectIsAbstained(): void
    {
        $admin = $this->admin();

        $vote = $this->voter->vote($this->token($admin), $this->hospital($admin), [EncounterAttribute::VIEW_CASES_IN_ANY_HOSPITAL]);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $vote);
    }

    public function testOtherAttributesAreAbstained(): void
    {
        $vote = $this->voter->vote($this->token($this->admin()), null, [EncounterAttribute::VIEW_CASES]);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $vote);
    }

    /**
     * @param list<EncounterGrantAction> $actions
     */
    private function grant(User $user, array $actions): void
    {
        if ([] === $actions) {
            return;
        }

        $hospital = $this->hospital($this->user());
        $this->hospitalGrant($hospital, $user);
        $this->encounterGrant($hospital, $user, $actions);
    }

    private function token(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
