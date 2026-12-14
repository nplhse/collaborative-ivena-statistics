<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Shared\Infrastructure\Audit\Repository\AuditEntryRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class UserImpersonationTest extends WebTestCase
{
    use Factories;
    use HasBrowser;

    public function testAdminCanImpersonateParticipant(): void
    {
        $target = UserFactory::createOne([
            'username' => 'participant',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'impersonator',
            ])
        ;

        $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user='.$target->getUserIdentifier())
            ->assertSuccessful()
            ->assertSeeIn('body', 'End impersonation')
            ->assertSeeIn('body', $target->getUserIdentifier())
            ->assertSeeElement('[data-testid="user-menu-avatar"].avatar-impersonating')
            ->assertElementAttributeContains('a[aria-label="Open user menu"] [data-controller="tooltip"]', 'title', 'As: '.$target->getUserIdentifier())
        ;
    }

    public function testNonAdminCannotImpersonate(): void
    {
        $target = UserFactory::createOne([
            'username' => 'target',
        ]);
        $user = UserFactory::createOne([
            'username' => 'regular',
        ]);

        $this->browser()
            ->actingAs($user)
            ->visit('/?_switch_user='.$target->getUserIdentifier())
            ->assertStatus(403)
        ;
    }

    public function testAdminCannotImpersonateOtherAdmin(): void
    {
        $targetAdmin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'other-admin',
            ]);
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'impersonator-admin',
            ])
        ;

        $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user='.$targetAdmin->getUserIdentifier())
            ->assertStatus(403)
        ;
    }

    public function testAdminCanExitImpersonation(): void
    {
        $target = UserFactory::createOne([
            'username' => 'exit-target',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'exit-admin',
            ])
        ;

        $browser = $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user='.$target->getUserIdentifier())
            ->assertSuccessful()
            ->assertSeeIn('body', 'End impersonation')
        ;

        $browser
            ->visit('/?_switch_user=_exit')
            ->assertSuccessful()
            ->assertNotSeeIn('body', 'End impersonation')
            ->assertSeeIn('body', $admin->getUserIdentifier())
        ;

        $adminId = $admin->getId();
        self::assertNotNull($adminId);

        $exits = self::getContainer()->get(AuditEntryRepository::class)->findBy(
            ['action' => 'impersonate_exit'],
            ['occurredAt' => 'DESC'],
            1,
        );

        self::assertCount(1, $exits);
        $entry = $exits[0];
        self::assertSame(User::class, $entry->getEntityClass());
        self::assertSame((string) $target->getId(), $entry->getEntityId());
        self::assertNotNull($entry->getActor());
        self::assertSame($adminId, $entry->getActor()->getId());
    }

    public function testExitWithoutImpersonationDoesNotFail(): void
    {
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'noop-exit-admin',
            ])
        ;

        $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user=_exit')
            ->assertSuccessful()
            ->assertNotSeeIn('body', 'End impersonation')
            ->assertSeeIn('body', $admin->getUserIdentifier())
        ;

        self::assertCount(0, self::getContainer()->get(AuditEntryRepository::class)->findBy(
            ['action' => 'impersonate_exit'],
        ));
    }

    public function testExitAfterSuccessfulExitDoesNotFail(): void
    {
        $target = UserFactory::createOne([
            'username' => 'double-exit-target',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'double-exit-admin',
            ])
        ;

        $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user='.$target->getUserIdentifier())
            ->assertSuccessful()
            ->visit('/?_switch_user=_exit')
            ->assertSuccessful()
            ->assertNotSeeIn('body', 'End impersonation')
            ->visit('/?_switch_user=_exit')
            ->assertSuccessful()
            ->assertNotSeeIn('body', 'End impersonation')
            ->assertSeeIn('body', $admin->getUserIdentifier())
        ;

        self::assertCount(1, self::getContainer()->get(AuditEntryRepository::class)->findBy(
            ['action' => 'impersonate_exit'],
        ));
    }

    public function testAnonymousExitImpersonationRedirectsToLogin(): void
    {
        $this->browser()
            ->interceptRedirects()
            ->visit('/?_switch_user=_exit')
            ->assertRedirectedTo('/login')
        ;
    }

    public function testImpersonationIsRecordedInAuditLog(): void
    {
        $target = UserFactory::createOne([
            'username' => 'audit-target',
            'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT'],
        ]);
        $admin = UserFactory::new()
            ->asAdmin()
            ->create([
                'username' => 'audit-admin',
            ])
        ;

        $this->browser()
            ->actingAs($admin)
            ->visit('/?_switch_user='.$target->getUserIdentifier())
            ->assertSuccessful()
        ;

        $adminId = $admin->getId();
        self::assertNotNull($adminId);

        $entries = self::getContainer()->get(AuditEntryRepository::class)->findBy(
            ['action' => 'impersonate'],
            ['occurredAt' => 'DESC'],
            1,
        );

        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame(User::class, $entry->getEntityClass());
        self::assertSame((string) $target->getId(), $entry->getEntityId());
        self::assertNotNull($entry->getActor());
        self::assertSame($adminId, $entry->getActor()->getId());
    }
}
