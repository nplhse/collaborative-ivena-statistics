<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Integration\Application\Overview;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Onboarding\Application\Overview\OnboardingOverviewService;
use App\Onboarding\Application\Overview\OnboardingProgressStatus;
use App\Onboarding\Application\Overview\ParticipantOnboardingDetail;
use App\Onboarding\Application\Overview\ParticipantOnboardingRow;
use App\Onboarding\Domain\Entity\UserOnboardingStep;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Infrastructure\Repository\UserOnboardingStepRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use App\User\Infrastructure\Repository\UserRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Participant onboarding of the admin overview (#2476), with the rules of the dashboard card. Fixture:
 *
 * | Account  | Roles               | Access                  | Stored steps                          | Done | Status      |
 * |----------|---------------------|-------------------------|---------------------------------------|------|-------------|
 * | anna     | participant         | owns a hospital         | 2, 4, 5, 6                            | 6/6  | completed   |
 * | bernd    | participant         | owns a hospital         | 2                                     | 2/6  | in progress |
 * | clara    | participant         | access grant with VIEW  | none                                  | 1/5  | in progress |
 * | dieter   | participant         | none                    | 1 (from before #1483, ignored)        | 0/5  | not started |
 * | erika    | administrator       | all hospitals           | none                                  | 1/5  | in progress |
 * | frank    | user only           | none                    | 2                                     | –    | not counted |
 * | gisela   | participant, removed| none                    | none                                  | –    | not counted |
 *
 * No hospital has a submission rhythm. Step 3 (rhythm, #2204) applies only to the owners anna and bernd: anna passed it
 * with her later steps, the others it does not apply to count as passed in the funnel and are left out of their
 * progress. Steps done per step: 1 → 4 (anna, bernd, clara, erika), 2 → 2 (anna, bernd), 3 → 4 (anna, clara, dieter,
 * erika), 4, 5, 6 → 1 (anna).
 */
final class OnboardingOverviewServiceTest extends DatabaseKernelTestCase
{
    public function testParticipantsAreCountedLikeTheDashboardCard(): void
    {
        $this->fixture();

        $overview = $this->service()->participants();

        self::assertSame(5, $overview->participantCount());
        self::assertSame(1, $overview->count(OnboardingProgressStatus::Completed));
        self::assertSame(3, $overview->count(OnboardingProgressStatus::InProgress));
        self::assertSame(1, $overview->count(OnboardingProgressStatus::NotStarted));
        self::assertSame(20.0, $overview->percent(OnboardingProgressStatus::Completed));
        self::assertSame(60.0, $overview->percent(OnboardingProgressStatus::InProgress));
        self::assertSame(
            ['request_clinic_access' => 4, 'verify_own_clinic' => 2, 'choose_submission_rhythm' => 4, 'start_first_import' => 1, 'view_explore_data' => 1, 'view_overview_statistics' => 1],
            $overview->completedPerStep,
        );
    }

    public function testEachParticipantShowsProgressCurrentStepAndLastActivity(): void
    {
        $this->fixture();

        $rows = [];
        foreach ($this->service()->participants()->participants as $row) {
            $rows[$row->username] = [$row->completedSteps.'/'.$row->totalSteps, $row->currentStep?->value, $row->lastActivityAt?->format('Y-m-d H:i'), $row->status()];
        }

        self::assertSame([
            'anna' => ['6/6', null, '2026-11-08 09:00', OnboardingProgressStatus::Completed],
            'bernd' => ['2/6', 'choose_submission_rhythm', '2026-11-03 09:00', OnboardingProgressStatus::InProgress],
            'clara' => ['1/5', 'verify_own_clinic', null, OnboardingProgressStatus::InProgress],
            // The stored step 1 from before #1483 neither counts nor gives a last activity.
            'dieter' => ['0/5', 'request_clinic_access', null, OnboardingProgressStatus::NotStarted],
            'erika' => ['1/5', 'verify_own_clinic', null, OnboardingProgressStatus::InProgress],
        ], $rows);
    }

    public function testRowsAreFilteredByStatusAndSorted(): void
    {
        $this->fixture();
        $overview = $this->service()->participants();

        $names = static fn (array $rows): array => array_map(static fn (ParticipantOnboardingRow $row): string => $row->username, $rows);

        self::assertSame(['bernd', 'clara', 'erika'], $names($overview->rows(OnboardingProgressStatus::InProgress, null, '', 'name', false)));
        self::assertSame(['anna', 'bernd', 'clara', 'erika', 'dieter'], $names($overview->rows(null, null, '', 'progress', true)), 'ties by account');
        self::assertSame(['dieter'], $names($overview->rows(OnboardingProgressStatus::NotStarted, null, '', 'registered', true)));
    }

    public function testNoParticipantsGiveNoShares(): void
    {
        $overview = $this->service()->participants();

        self::assertSame(0, $overview->participantCount());
        self::assertNull($overview->percent(OnboardingProgressStatus::Completed));
    }

    /**
     * bernd owns a hospital and stored step 2; clara has a VIEW grant only, so once she stored step 2 the import step
     * is locked by the missing permission; dieter's stored step 1 from before #1483 is shown with its time but open.
     */
    public function testTheDetailShowsEveryStepWithItsState(): void
    {
        $this->fixture();
        $clara = $this->user('clara');
        $this->store($clara, OnboardingStepKey::VerifyOwnClinic, '2026-11-09 09:00');

        self::assertSame([
            'request_clinic_access' => ['auto_done', null],
            'verify_own_clinic' => ['done', '2026-11-03 09:00'],
            'choose_submission_rhythm' => ['open', null],
            'start_first_import' => ['locked_earlier_step', null],
            'view_explore_data' => ['locked_earlier_step', null],
            'view_overview_statistics' => ['locked_earlier_step', null],
        ], $this->states('bernd'));
        self::assertSame(['auto_done', 'done', 'not_applicable', 'locked_permission', 'locked_earlier_step', 'locked_earlier_step'], array_column($this->states('clara'), 0));
        self::assertSame(['open', '2026-10-01 09:00'], $this->states('dieter')['request_clinic_access']);
        self::assertSame('2/6', $this->detail('bernd')->row?->completedSteps.'/'.$this->detail('bernd')->row?->totalSteps);
        self::assertSame(['done', null], $this->states('anna')['choose_submission_rhythm'], 'passed with the later steps');
    }

    /**
     * The rhythm step of bernd completes by itself once his hospital has a rhythm, or when he marks it done (#2204).
     */
    public function testTheRhythmStepIsDoneThroughTheRhythmOrByHand(): void
    {
        $this->fixture();
        $bernd = $this->user('bernd');
        $this->store($bernd, OnboardingStepKey::ChooseSubmissionRhythm, '2026-11-04 09:00');

        self::assertSame(['done', '2026-11-04 09:00'], $this->states('bernd')['choose_submission_rhythm']);
        self::assertSame('open', $this->states('bernd')['start_first_import'][0]);

        $hospital = $bernd->getHospitals()->first();
        self::assertInstanceOf(Hospital::class, $hospital);
        $hospital->setSubmissionRhythm(SubmissionRhythm::Quarterly);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        self::assertSame('auto_done', $this->states('bernd')['choose_submission_rhythm'][0]);
    }

    public function testTheDetailOfANonParticipantHasNoStepsAndARemovedAccountNone(): void
    {
        $this->fixture();

        $frank = $this->detail('frank');
        self::assertNull($frank->row);
        self::assertSame([], $frank->steps);
        self::assertNull($this->service()->participant((int) $this->user('gisela')->getId()));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    private function states(string $username): array
    {
        $states = [];
        foreach ($this->detail($username)->steps as $step) {
            $states[$step->key->value] = [$step->state->value, $step->completedAt?->format('Y-m-d H:i')];
        }

        return $states;
    }

    private function detail(string $username): ParticipantOnboardingDetail
    {
        $detail = $this->service()->participant((int) $this->user($username)->getId());
        self::assertInstanceOf(ParticipantOnboardingDetail::class, $detail);

        return $detail;
    }

    private function user(string $username): User
    {
        $user = self::getContainer()->get(UserRepository::class)->findOneBy(['username' => $username]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function fixture(): void
    {
        $anna = $this->participant('anna');
        $bernd = $this->participant('bernd');
        $clara = $this->participant('clara');
        $dieter = $this->participant('dieter');
        UserFactory::createOne(['username' => 'erika', 'roles' => ['ROLE_USER', 'ROLE_ADMIN']]);
        $frank = UserFactory::createOne(['username' => 'frank', 'roles' => ['ROLE_USER']]);
        $gisela = $this->participant('gisela');
        // Marked removed without the rest of the removal, so only the marker can leave the account out.
        self::getContainer()->get(Connection::class)->update('"user"', ['deleted_at' => '2026-11-10 10:00:00'], ['id' => $gisela->getId()]);

        HospitalFactory::createOne(['owner' => $anna, 'createdBy' => $anna]);
        $berndsHospital = HospitalFactory::createOne(['owner' => $bernd, 'createdBy' => $bernd]);
        HospitalAccessGrantFactory::createOne([
            'hospital' => $berndsHospital,
            'user' => $clara,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $bernd,
        ]);

        $this->store($anna, OnboardingStepKey::VerifyOwnClinic, '2026-11-02 09:00');
        $this->store($anna, OnboardingStepKey::StartFirstImport, '2026-11-04 09:00');
        $this->store($anna, OnboardingStepKey::ViewOverviewStatistics, '2026-11-08 09:00');
        $this->store($anna, OnboardingStepKey::ViewExploreData, '2026-11-06 09:00');
        $this->store($bernd, OnboardingStepKey::VerifyOwnClinic, '2026-11-03 09:00');
        $this->store($dieter, OnboardingStepKey::RequestClinicAccess, '2026-10-01 09:00');
        $this->store($frank, OnboardingStepKey::VerifyOwnClinic, '2026-11-05 09:00');
    }

    private function participant(string $username): User
    {
        return UserFactory::createOne(['username' => $username, 'roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function store(User $user, OnboardingStepKey $step, string $completedAt): void
    {
        self::getContainer()->get(UserOnboardingStepRepository::class)->save(new UserOnboardingStep($user, $step, new \DateTimeImmutable($completedAt)));
    }

    private function service(): OnboardingOverviewService
    {
        return self::getContainer()->get(OnboardingOverviewService::class);
    }
}
