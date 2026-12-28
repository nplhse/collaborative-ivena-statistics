<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Account;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a user, I switch on the sign-in link in my settings. Later I ask for a link instead of typing my password,
 * receive it by mail, open it, confirm and am signed in.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class SignInWithLoginLinkStoryTest extends AcceptanceTestCase
{
    public function testAUserSwitchesOnTheLoginLinkAndSignsInWithIt(): void
    {
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true, 'loginLinkEnabled' => false]);
        $browser = $this->loginWithConsent($this->browser(), 'alice')
            ->visit('/settings/login-link')
            ->click('Switch on')
            ->assertSeeIn('[data-test="login-link-status"]', 'On')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $browser
            ->visit('/login/link')
            ->fillField('identifier', 'alice@example.test')
            ->interceptRedirects()
            ->click('Send me a sign-in link')
        ;
        $link = $this->linkInMail('alice@example.test', '/login/link/check');

        $browser
            ->followRedirects()
            ->visit($link)
            ->assertSeeIn('h1', 'Confirm sign-in')
            ->click('Sign in')
            ->assertSeeIn('#user_name', 'alice')
        ;
    }
}
