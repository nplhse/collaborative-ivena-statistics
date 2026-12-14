<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\Query;

use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\Explore\BoardMember;
use App\User\Application\Explore\UserHospitalRelation;
use App\User\Application\Explore\UserHospitalSummary;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Query\BoardMembersQuery;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Who `board_members()` lists and in which order (#1845). What the page shows per viewer is in the functional
 * `PageControllerTest`; how the hospitals of a user are merged in `UserHospitalRelationsQueryTest`.
 */
#[CoversClass(BoardMembersQuery::class)]
final class BoardMembersQueryTest extends DatabaseKernelTestCase
{
    public function testListsEnabledBoardMembersOnly(): void
    {
        UserFactory::new()->asBoardMember()->create(['username' => 'erika']);
        UserFactory::new()->asBoardMember()->create(['username' => 'disabled', 'isEnabled' => false]);
        // No role hierarchy: an administrator is no board member.
        UserFactory::new()->asAdmin()->create(['username' => 'admin-only']);
        UserFactory::createOne(['username' => 'plain']);
        $noUsername = UserFactory::new()->asBoardMember()->create(['username' => 'no-username']);
        $this->writeRaw($noUsername, 'username', '');

        $members = $this->query()();

        self::assertSame(['erika'], $this->usernames($members));
    }

    public function testSortsByTheTrimmedDisplayNameOrUsernameIgnoringCaseThenById(): void
    {
        UserFactory::new()->asBoardMember()->create(['username' => 'erika', 'displayName' => 'Erika Muster']);
        $bert = UserFactory::new()->asBoardMember()->create(['username' => 'zz-bert']);
        UserFactory::new()->asBoardMember()->create(['username' => 'carla']);
        $anton = UserFactory::new()->asBoardMember()->create(['username' => 'anton']);
        // Same display name: the older account (lower id) comes first, although its username sorts later.
        UserFactory::new()->asBoardMember()->create(['username' => 'dora-b', 'displayName' => 'Dora']);
        UserFactory::new()->asBoardMember()->create(['username' => 'dora-a', 'displayName' => 'Dora']);
        // Names stored before the entity normalised them: spaces around, lower case, blank.
        $this->writeRaw($bert, 'display_name', '  bert beispiel ');
        $this->writeRaw($anton, 'display_name', '   ');

        $members = $this->query()();

        // sort keys: anton, bert beispiel, carla, dora, dora, erika muster
        self::assertSame(['anton', 'zz-bert', 'carla', 'dora-b', 'dora-a', 'erika'], $this->usernames($members));
    }

    public function testEachMemberCarriesTheirHospitals(): void
    {
        $erika = UserFactory::new()->asBoardMember()->create(['username' => 'erika']);
        UserFactory::new()->asBoardMember()->create(['username' => 'carla']);
        HospitalFactory::createOne(['name' => 'Klinikum Süd', 'owner' => $erika]);
        HospitalFactory::createOne(['name' => 'Klinikum Nord', 'owner' => $erika]);
        HospitalAccessGrantFactory::createOne([
            'user' => $erika,
            'hospital' => HospitalFactory::createOne(['name' => 'Grant Klinik', 'owner' => UserFactory::createOne()]),
        ]);

        $members = $this->query()();

        self::assertSame([
            'carla' => [],
            'erika' => [
                ['Klinikum Nord', UserHospitalRelation::OWNER],
                ['Klinikum Süd', UserHospitalRelation::OWNER],
                ['Grant Klinik', UserHospitalRelation::ACCESS],
            ],
        ], array_combine($this->usernames($members), array_map(
            static fn (BoardMember $member): array => array_map(
                static fn (UserHospitalSummary $hospital): array => [$hospital->name, $hospital->relation],
                $member->hospitals,
            ),
            $members,
        )));
    }

    private function query(): BoardMembersQuery
    {
        return self::getContainer()->get(BoardMembersQuery::class);
    }

    /**
     * @param list<BoardMember> $members
     *
     * @return list<string>
     */
    private function usernames(array $members): array
    {
        return array_map(static fn (BoardMember $member): string => $member->username, $members);
    }

    /** Writes a value the entity setters would reject or normalise. */
    private function writeRaw(User $user, string $column, string $value): void
    {
        self::getContainer()->get(Connection::class)->update('"user"', [$column => $value], ['id' => $user->getId()]);
    }
}
