<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Account;

use App\Tests\Acceptance\AcceptanceTestCase;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a visitor, I register with a username, an email address and a password and accept the terms of use. I receive
 * a confirmation mail, confirm my address with its link and can then sign in.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class RegisterAndSignInStoryTest extends AcceptanceTestCase
{
    public function testAVisitorRegistersConfirmsTheAddressAndSignsIn(): void
    {
        $browser = $this->acceptEssentialCookies($this->browser())
            ->visit('/register')
            ->fillField('registration_form[username]', 'alice')
            ->fillField('registration_form[email]', 'alice@example.test')
            ->fillField('registration_form[plainPassword]', 'Gr33n-Valley-Lantern-42!')
            ->checkField('registration_form[acceptTerms]')
            // The mail goes out with the form request, before the redirect.
            ->interceptRedirects()
            ->click('Register')
        ;
        $confirmation = $this->linkInMail('alice@example.test', '/verify/email');

        $browser
            ->followRedirects()
            ->assertSeeIn('h2', 'Check your email')
            ->visit($confirmation)
            ->assertSee('Your email address has been confirmed. You can sign in now.')
        ;

        $this->loginWithConsent($browser, 'alice', 'Gr33n-Valley-Lantern-42!')
            ->assertSeeIn('#user_name', 'alice')
        ;
    }
}
