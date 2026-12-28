<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Security;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\Infrastructure\Security\EncounterUploadPermission;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Upload permission of a stored user outside a request (ADR 028): the beta role (also reached through
 * ROLE_ADMIN) and the UPLOAD grant for the hospital and the plugin, or ROLE_ADMIN (#2900).
 */
#[ResetDatabase]
final class EncounterUploadPermissionTest extends KernelTestCase
{
    use EncounterTestFixtures;

    private const array BETA = ['ROLE_USER', 'ROLE_PARTICIPANT', 'ROLE_ENCOUNTER_BETA'];

    private Hospital $hospital;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->hospital = $this->hospital($this->user());
    }

    /**
     * @return iterable<string, array{list<string>, list<EncounterGrantAction>, bool}>
     */
    public static function users(): iterable
    {
        yield 'beta user with upload' => [self::BETA, [EncounterGrantAction::Upload], true];
        yield 'beta user with view cases and review' => [self::BETA, [EncounterGrantAction::ViewCases, EncounterGrantAction::Review], false];
        yield 'beta user without grant' => [self::BETA, [], false];
        yield 'user without beta role with upload' => [['ROLE_USER', 'ROLE_PARTICIPANT'], [EncounterGrantAction::Upload], false];
        yield 'admin without grant' => [['ROLE_USER', 'ROLE_ADMIN'], [], true];
    }

    /**
     * @param list<string>               $roles
     * @param list<EncounterGrantAction> $actions no grant when empty
     */
    #[DataProvider('users')]
    public function testTheBetaRoleAndTheUploadGrantOrTheAdminRoleAreNeeded(array $roles, array $actions, bool $expected): void
    {
        $user = $this->user($roles);
        $this->grant($this->hospital, $user, $actions);

        $allows = $this->permission()->allows($user, $this->hospital, 'ed_visit');

        self::assertSame($expected, $allows);
    }

    public function testAnUploadGrantForAnotherHospitalDoesNotCount(): void
    {
        $user = $this->user();
        $this->grant($this->hospital($this->user()), $user, [EncounterGrantAction::Upload]);

        $allows = $this->permission()->allows($user, $this->hospital, 'ed_visit');

        self::assertFalse($allows);
    }

    /**
     * @return iterable<string, array{string|null, string|null, bool}>
     */
    public static function plugins(): iterable
    {
        yield 'grant for all plugins, upload for a plugin' => [null, 'ed_visit', true];
        yield 'grant for all plugins, upload of a removed plugin' => [null, null, true];
        yield 'grant for the plugin' => ['ed_visit', 'ed_visit', true];
        yield 'grant for another plugin' => ['inpatient_stay', 'ed_visit', false];
        yield 'grant for a plugin, upload of a removed plugin' => ['ed_visit', null, false];
    }

    #[DataProvider('plugins')]
    public function testTheUploadGrantMustApplyToThePluginOfTheImport(?string $grantPlugin, ?string $importPlugin, bool $expected): void
    {
        $user = $this->user();
        $this->hospitalGrant($this->hospital, $user);
        $this->encounterGrant($this->hospital, $user, [EncounterGrantAction::Upload], $grantPlugin);

        $allows = $this->permission()->allows($user, $this->hospital, $importPlugin);

        self::assertSame($expected, $allows);
    }

    /**
     * @param list<EncounterGrantAction> $actions
     */
    private function grant(Hospital $hospital, User $user, array $actions): void
    {
        if ([] === $actions) {
            return;
        }

        $this->hospitalGrant($hospital, $user);
        $this->encounterGrant($hospital, $user, $actions);
    }

    private function permission(): EncounterUploadPermission
    {
        $permission = self::getContainer()->get(EncounterUploadPermission::class);
        self::assertInstanceOf(EncounterUploadPermission::class, $permission);

        return $permission;
    }
}
