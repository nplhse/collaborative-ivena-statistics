<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Account;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a user who forgot the password, I request a reset with my email address, receive a mail with a link, set a new
 * password and sign in with it; the old password no longer works.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class ResetForgottenPasswordStoryTest extends AcceptanceTestCase
{
    public function testAUserResetsAForgottenPasswordAndSignsInWithTheNewOne(): void
    {
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true]);

        $browser = $this->acceptEssentialCookies($this->browser())
            ->visit('/reset-password')
            ->fillField('Email', 'alice@example.test')
            ->interceptRedirects()
            ->click('Send reset email')
        ;
        $reset = $this->linkInMail('alice@example.test', '/reset-password/reset/');

        $browser
            ->followRedirects()
            ->assertOn('/reset-password/check-email')
            ->visit($reset)
            ->fillField('New password', 'Gr33n-Valley-Lantern-42!')
            ->fillField('Repeat new password', 'Gr33n-Valley-Lantern-42!')
            ->click('Save new password')
            ->assertOn('/login')
        ;

        $this->loginWithConsent($browser, 'alice', 'Gr33n-Valley-Lantern-42!')
            ->assertSeeIn('#user_name', 'alice')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;
        $this->loginWithConsent($browser, 'alice', 'password')
            ->assertNotSeeElement('#user_name')
        ;
    }
}
