<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Application\Explore;

use App\User\Application\Explore\UserPublicRoleResolver;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

#[CoversClass(UserPublicRoleResolver::class)]
final class UserPublicRoleResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, array{admin: bool, participant: bool, boardMember: bool, userOnly: bool}}>
     */
    public static function roles(): iterable
    {
        yield 'user only' => [[UserRole::USER], ['admin' => false, 'participant' => false, 'boardMember' => false, 'userOnly' => true]];
        yield 'participant' => [[UserRole::USER, UserRole::PARTICIPANT], ['admin' => false, 'participant' => true, 'boardMember' => false, 'userOnly' => false]];
        // The flags follow the role hierarchy (#1821): an admin is a participant with or without the stored role.
        yield 'admin without stored participant role' => [[UserRole::USER, UserRole::ADMIN], ['admin' => true, 'participant' => true, 'boardMember' => false, 'userOnly' => false]];
        yield 'admin with stored participant role' => [[UserRole::USER, UserRole::ADMIN, UserRole::PARTICIPANT], ['admin' => true, 'participant' => true, 'boardMember' => false, 'userOnly' => false]];
        yield 'board member and participant' => [[UserRole::USER, UserRole::PARTICIPANT, UserRole::BOARD_MEMBER], ['admin' => false, 'participant' => true, 'boardMember' => true, 'userOnly' => false]];
        // Exact role names: a role whose name contains another one does not count as that role.
        yield 'role name containing another' => [[UserRole::USER, 'ROLE_PARTICIPANT_REVIEWER'], ['admin' => false, 'participant' => false, 'boardMember' => false, 'userOnly' => true]];
    }

    /**
     * @param list<string>                                                             $roles
     * @param array{admin: bool, participant: bool, boardMember: bool, userOnly: bool} $expected
     */
    #[DataProvider('roles')]
    public function testFlagsFollowTheEffectiveRoles(array $roles, array $expected): void
    {
        $resolver = new UserPublicRoleResolver(new RoleHierarchy([
            // as in config/packages/security.yaml
            UserRole::ADMIN => [UserRole::PARTICIPANT, UserRole::REVIEW_INDICATIONS, UserRole::ENCOUNTER_BETA, UserRole::ENCOUNTER_CATALOG_REVIEWER],
        ]));
        $user = new User()->setRoles($roles);

        $flags = [
            'admin' => $resolver->isAdmin($user),
            'participant' => $resolver->isParticipant($user),
            'boardMember' => $resolver->isBoardMember($user),
            'userOnly' => $resolver->isUserOnly($user),
        ];

        self::assertSame($expected, $flags);
    }
}
