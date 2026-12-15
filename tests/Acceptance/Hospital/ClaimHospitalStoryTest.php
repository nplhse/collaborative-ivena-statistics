<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Hospital;

use App\Allocation\Domain\Enum\HospitalAssignmentReason;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Repository\HospitalAssignmentRequestRepository;
use App\Tests\Acceptance\AcceptanceTestCase;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\Group;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * As a participant, I ask for the hospital I work for. An administrator approves my request, and the hospital then
 * shows up under My Hospitals.
 */
#[Group('acceptance')]
#[ResetDatabase]
final class ClaimHospitalStoryTest extends AcceptanceTestCase
{
    public function testAParticipantClaimsAHospitalAndSeesItAfterTheApproval(): void
    {
        $alice = UserFactory::new()->asParticipant()->create(['username' => 'alice', 'isVerified' => true]);
        UserFactory::new()->asAdmin()->create(['username' => 'admin', 'isVerified' => true]);
        $hospital = HospitalFactory::createOne(['name' => 'Klinikum Süd', 'owner' => UserFactory::createOne()]);

        $browser = $this->loginWithConsent($this->browser(), 'alice')
            ->visit('/hospitals')
            ->assertElementCount('[data-testid="my-hospitals-card"]', 0)
            ->visit('/hospitals/requests/new')
            // Without JavaScript, the exact name from the suggestions selects the hospital.
            ->fillField('hospital_assignment_request[hospitalName]', sprintf('Klinikum Süd (%s)', $hospital->getAddress()->getCity()))
            ->selectFieldOption('hospital_assignment_request[reason]', HospitalAssignmentReason::DataSubmission->value)
            ->click('Send request')
            ->assertOn('/hospitals/requests')
            ->assertSeeIn('[data-testid="hospital-assignment-request"]', 'Klinikum Süd')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $request = self::getContainer()->get(HospitalAssignmentRequestRepository::class)->findForRequester($alice)[0];
        $this->loginWithConsent($browser, 'admin')
            ->visit('/admin/hospital-assignment-request')
            ->assertSeeIn('table', 'Klinikum Süd')
            ->visit('/admin/hospital-assignment-request/'.$request->getId())
            ->click('Approve and grant access')
            ->visit('/')
            ->click('[data-testid="user-menu-logout"]')
        ;

        $this->loginWithConsent($browser, 'alice')
            ->visit('/hospitals')
            ->assertSeeIn('[data-testid="my-hospitals-card"]', 'Klinikum Süd')
        ;
    }
}
