<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Other;

use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a user, I send feedback from the page I am on. An administrator finds it in the feedback inbox.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class SendFeedbackStoryTest extends AcceptanceTestCase
{
    public function testAUserSendsFeedbackAndAnAdministratorReadsIt(): void
    {
        UserFactory::new()->asParticipant()->create(['username' => 'alice', 'isVerified' => true]);
        UserFactory::new()->asAdmin()->create(['username' => 'admin', 'isVerified' => true]);

        $browser = $this->loginWithConsent($this->browser(), 'alice')
            ->visit('/explore/hospital')
            ->selectFieldOption('feedback_submit[category]', 'bug')
            ->fillField('feedback_submit[message]', 'The hospital list forgets my filter.')
            // In the browser, feedback-context_controller.js adds the page, so the user returns to it; here the
            // form falls back to the start page.
            ->click('Submit')
            ->assertSeeElement('.alert-success')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'admin')
            ->visit('/admin/feedback')
            ->assertSee('Feedback — 1 open')
            ->assertSee('The hospital list forgets my filter.')
        ;
    }
}
