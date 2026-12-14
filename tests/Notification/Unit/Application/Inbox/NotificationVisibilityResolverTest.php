<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Inbox;

use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Application\Inbox\NotificationVisibility;
use App\Notification\Application\Inbox\NotificationVisibilityResolver;
use App\Notification\Domain\Enum\NotificationAccessScope;
use App\Tests\Notification\Doubles\RecordingHospitalAccess;
use App\Tests\Support\Notification\InboxEntries;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Role\RoleHierarchy;

final class NotificationVisibilityResolverTest extends TestCase
{
    #[DataProvider('entries')]
    public function testAppliesTheScopeRules(InboxEntry $entry, NotificationVisibility $expected): void
    {
        $resolver = new NotificationVisibilityResolver(new RecordingHospitalAccess([10]), new RoleHierarchy(['ROLE_ADMIN' => ['ROLE_PARTICIPANT']]));

        $visibility = $resolver->resolve($this->admin(), [$entry]);

        self::assertSame([$entry->id => $expected], $visibility);
    }

    /**
     * @return iterable<string, array{InboxEntry, NotificationVisibility}>
     */
    public static function entries(): iterable
    {
        yield 'no scope' => [InboxEntries::entry(1, NotificationAccessScope::None), NotificationVisibility::Visible];
        yield 'accessible hospital' => [InboxEntries::entry(2, NotificationAccessScope::Hospital, hospitalId: 10), NotificationVisibility::Visible];
        yield 'hospital without access' => [InboxEntries::entry(3, NotificationAccessScope::Hospital, hospitalId: 20), NotificationVisibility::Redacted];
        yield 'hospital scope without reference' => [InboxEntries::entry(4, NotificationAccessScope::Hospital), NotificationVisibility::Redacted];
        yield 'role reached through the hierarchy' => [InboxEntries::entry(5, NotificationAccessScope::Role, role: 'ROLE_PARTICIPANT'), NotificationVisibility::Visible];
        yield 'role not held' => [InboxEntries::entry(6, NotificationAccessScope::Role, role: 'ROLE_BOARD_MEMBER'), NotificationVisibility::Hidden];
        yield 'role scope without role' => [InboxEntries::entry(7, NotificationAccessScope::Role), NotificationVisibility::Hidden];
    }

    public function testChecksHospitalAccessOncePerBatchWithDistinctIds(): void
    {
        $access = new RecordingHospitalAccess([10]);
        $resolver = new NotificationVisibilityResolver($access, new RoleHierarchy([]));

        $resolver->resolve($this->admin(), [
            InboxEntries::entry(1, NotificationAccessScope::Hospital, hospitalId: 10),
            InboxEntries::entry(2, NotificationAccessScope::Hospital, hospitalId: 20),
            InboxEntries::entry(3, NotificationAccessScope::Hospital, hospitalId: 10),
            InboxEntries::entry(4, NotificationAccessScope::None),
        ]);

        self::assertSame([[10, 20]], $access->calls);
    }

    public function testSkipsTheHospitalLookupWithoutHospitalScopedEntries(): void
    {
        $access = new RecordingHospitalAccess([]);
        $resolver = new NotificationVisibilityResolver($access, new RoleHierarchy([]));

        $resolver->resolve(new User(), [InboxEntries::entry(1, NotificationAccessScope::None)]);

        self::assertSame([], $access->calls);
    }

    private function admin(): User
    {
        $viewer = new User();
        $viewer->setRoles(['ROLE_ADMIN']);

        return $viewer;
    }
}
