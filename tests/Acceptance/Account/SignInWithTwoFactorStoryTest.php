<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Account;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DomCrawler\Crawler;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a user, I set up two-factor authentication with an authenticator app: I add the shown key to the app and switch
 * it on with its first code. At my next sign-in, the password alone is not enough; I enter the current code of the
 * app and am signed in.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class SignInWithTwoFactorStoryTest extends AcceptanceTestCase
{
    public function testAUserSetsUpTwoFactorAndSignsInWithACode(): void
    {
        UserFactory::createOne(['username' => 'alice', 'email' => 'alice@example.test', 'isVerified' => true]);
        $secret = '';
        $browser = $this->loginWithConsent($this->browser(), 'alice')
            ->visit('/settings/two-factor')
            ->use(static function (Crawler $crawler) use (&$secret): void {
                $secret = str_replace(' ', '', $crawler->filter('[data-test="two-factor-secret"]')->text());
            })
        ;
        // The authenticator app, which knows the key from the QR code and reads the same clock as the application.
        $app = TOTP::createFromSecret($secret, Clock::get());

        $browser
            ->fillField('code', $app->now())
            ->click('Switch on')
            ->assertSeeElement('[data-test="two-factor-backup-codes"]')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'alice')
            ->assertOn('/2fa')
            ->assertNotSeeElement('#user_name')
            ->fillField('_auth_code', $app->now())
            ->click('Verify')
            ->assertSeeIn('#user_name', 'alice')
        ;
    }
}
