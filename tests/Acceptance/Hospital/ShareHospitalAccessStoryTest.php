<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Hospital;

use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\InputFormField;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As the owner of a hospital, I give a colleague access to its data and statistics. My colleague then sees the
 * hospital under My Hospitals. When I remove the access again, the hospital is gone for my colleague.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class ShareHospitalAccessStoryTest extends AcceptanceTestCase
{
    public function testAnOwnerGivesAColleagueAccessAndRemovesItAgain(): void
    {
        $alice = UserFactory::new()->asParticipant()->create(['username' => 'alice', 'isVerified' => true]);
        $bob = UserFactory::new()->asParticipant()->create(['username' => 'bob', 'isVerified' => true]);
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Nord', 'owner' => $alice]);
        $accessPage = '/hospitals/'.$hospital->getId().'/edit/access';

        $browser = $this->loginWithConsent($this->browser(), 'alice')->visit($accessPage.'/new');
        // In the browser, the user search (datalist-chooser_controller.js) puts the chosen user's id into the hidden
        // field; the test does the same and ticks "View Details" and "Access Statistics".
        $form = $browser->crawler()->selectButton('Save')->form();
        $user = $form->get('hospital_access_grant[user]');
        self::assertInstanceOf(InputFormField::class, $user);
        $user->setValue((string) $bob->getId());
        $permissions = $form->get('hospital_access_grant[permissionChoices]');
        self::assertIsArray($permissions);
        foreach ($permissions as $permission) {
            self::assertInstanceOf(ChoiceFormField::class, $permission);
            if (\in_array($permission->availableOptionValues()[0], [(string) HospitalPermission::View->value, (string) HospitalPermission::Statistics->value], true)) {
                $permission->tick();
            }
        }
        $browser->client()->submit($form);
        $browser
            ->assertOn($accessPage)
            ->assertSee('Access grant created.')
            ->assertSeeIn('.access-grants-matrix__user-td', 'bob')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'bob')
            ->visit('/hospitals')
            ->assertSeeIn('[data-testid="my-hospitals-card"]', 'Klinikum Nord')
            ->visit($accessPage)
            ->assertStatus(403)
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'alice')
            ->visit($accessPage)
            ->click('Delete')
            ->assertSee('Access grant removed.')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'bob')
            ->visit('/hospitals')
            ->assertElementCount('[data-testid="my-hospitals-card"]', 0)
        ;
    }
}
