<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Other;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As an administrator, I am told by mail when someone registers. With the link in that mail I make the new user a
 * participant. The user receives a welcome mail and can then ask for a hospital.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class MakeParticipantStoryTest extends AcceptanceTestCase
{
    public function testAnAdministratorMakesANewUserAParticipant(): void
    {
        UserFactory::new()->asAdmin()->create(['username' => 'admin', 'email' => 'admin@example.test', 'isVerified' => true]);

        $browser = $this->acceptEssentialCookies($this->browser())
            ->visit('/register')
            ->fillField('registration_form[username]', 'alice')
            ->fillField('registration_form[email]', 'alice@example.test')
            ->fillField('registration_form[plainPassword]', 'Gr33n-Valley-Lantern-42!')
            ->checkField('registration_form[acceptTerms]')
            ->interceptRedirects()
            ->click('Register')
        ;
        $confirmation = $this->linkInMail('alice@example.test', '/verify/email');
        $grant = $this->linkInMail('admin@example.test', '/grant-participant');

        $browser
            ->followRedirects()
            ->visit($confirmation)
        ;
        $this->loginWithConsent($browser, 'alice', 'Gr33n-Valley-Lantern-42!')
            ->visit('/hospitals/requests/new')
            ->assertStatus(403)
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'admin')
            ->interceptRedirects()
            ->visit($grant)
        ;
        self::assertMatchesRegularExpression('/^Welcome to /', (string) $this->lastMailTo('alice@example.test')->getSubject());
        $browser
            ->followRedirects()
            ->assertSee('Participant role has been granted.')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'alice', 'Gr33n-Valley-Lantern-42!')
            ->visit('/hospitals/requests/new')
            ->assertSuccessful()
            ->assertSeeElement('form[name="hospital_assignment_request"]')
        ;
    }
}
