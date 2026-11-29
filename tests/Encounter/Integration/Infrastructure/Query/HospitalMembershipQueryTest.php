<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\Query;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Infrastructure\Query\HospitalMembershipQuery;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Members of hospital H: its owner "carol" (who also holds a hospital grant) and the grantees "Bob" and "alice";
 * "dave" holds a grant for another hospital only, "erin" has no relation.
 */
#[ResetDatabase]
final class HospitalMembershipQueryTest extends KernelTestCase
{
    use EncounterTestFixtures;
    use Factories;

    private Hospital $hospital;

    /** @var array<string, User> */
    private array $users = [];

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->users = [
            'carol' => $this->user(username: 'carol'),
            'Bob' => $this->user(username: 'Bob'),
            'alice' => $this->user(username: 'alice'),
            'dave' => $this->user(username: 'dave'),
            'erin' => $this->user(username: 'erin'),
        ];

        $this->hospital = $this->hospital($this->users['carol']);
        $this->hospitalGrant($this->hospital, $this->users['carol']);
        $this->hospitalGrant($this->hospital, $this->users['Bob']);
        $this->hospitalGrant($this->hospital, $this->users['alice']);
        $this->hospitalGrant($this->hospital($this->user()), $this->users['dave']);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function relations(): iterable
    {
        yield 'owner' => ['carol', true];
        yield 'grantee' => ['alice', true];
        yield 'grantee of another hospital' => ['dave', false];
        yield 'no relation' => ['erin', false];
    }

    #[DataProvider('relations')]
    public function testOwnersAndGranteesHaveHospitalAccess(string $username, bool $expected): void
    {
        $hasAccess = $this->query()->hasHospitalAccess($this->users[$username], $this->hospital);

        self::assertSame($expected, $hasAccess);
    }

    public function testAnUnsavedUserHasNoHospitalAccess(): void
    {
        $hasAccess = $this->query()->hasHospitalAccess(new User(), $this->hospital);

        self::assertFalse($hasAccess);
    }

    public function testMembersAreOwnerAndGranteesOnceEachByUsernameIgnoringCase(): void
    {
        $members = $this->query()->findMembers($this->hospital);

        self::assertSame(['alice', 'Bob', 'carol'], array_map(static fn (User $user): ?string => $user->getUsername(), $members));
    }

    public function testAHospitalWithoutOwnerHasItsGranteesAsMembers(): void
    {
        $hospital = $this->hospital(null);
        $this->hospitalGrant($hospital, $this->users['erin']);

        $members = $this->query()->findMembers($hospital);

        self::assertSame([$this->users['erin']], $members);
    }

    public function testAnUnsavedHospitalHasNoMembers(): void
    {
        $members = $this->query()->findMembers(new Hospital());

        self::assertSame([], $members);
    }

    private function query(): HospitalMembershipQuery
    {
        $query = self::getContainer()->get(HospitalMembershipQuery::class);
        self::assertInstanceOf(HospitalMembershipQuery::class, $query);

        return $query;
    }
}
