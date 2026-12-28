<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Integration\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentReason;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Domain\HospitalPermissionMask;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Onboarding\Application\Dto\OnboardingStepView;
use App\Onboarding\Application\OnboardingStepCatalog;
use App\Onboarding\Domain\Enum\ClinicAccessStatus;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Looking up the access, the request state and the links. Which step is open or done for which access is covered by
 * OnboardingStepRulesTest.
 */
final class OnboardingStepCatalogTest extends DatabaseKernelTestCase
{
    private OnboardingStepCatalog $catalog;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->catalog = self::getContainer()->get(OnboardingStepCatalog::class);
    }

    public function testNonParticipantGetsNoSteps(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $steps = $this->catalog->buildStepsForUser($user, []);

        self::assertSame([], $steps);
    }

    public function testAdministratorWithoutStoredParticipantRoleGetsTheSteps(): void
    {
        $admin = UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_ADMIN']]);

        $steps = $this->catalog->buildStepsForUser($admin, []);

        self::assertCount(5, $steps);
    }

    public function testParticipantWithoutHospitalCanOnlyRequestAccess(): void
    {
        $user = $this->participant();

        $steps = $this->catalog->buildStepsForUser($user, []);

        self::assertSame([
            'request_clinic_access' => true,
            'verify_own_clinic' => false,
            'start_first_import' => false,
            'view_explore_data' => false,
            'view_overview_statistics' => false,
        ], $this->actionable($steps));
    }

    public function testOwnerWithEveryPreviousStepDoneCanOpenEveryFurtherStep(): void
    {
        $owner = $this->ownerWithHospital();

        $steps = $this->catalog->buildStepsForUser($owner, [
            OnboardingStepKey::VerifyOwnClinic->value => true,
            OnboardingStepKey::StartFirstImport->value => true,
            OnboardingStepKey::ViewExploreData->value => true,
        ]);

        self::assertSame([
            'request_clinic_access' => null,
            'verify_own_clinic' => '/hospitals',
            'choose_submission_rhythm' => sprintf('/hospitals/%d/edit/participation', $this->firstHospitalId($owner)),
            'start_first_import' => '/import/new',
            'view_explore_data' => '/explore/allocation?hospitalFilter=my_hospitals',
            'view_overview_statistics' => '/statistics/',
        ], $this->actionUrls($steps));
    }

    public function testOwnerWithoutRhythmIsAskedToChooseOneOnTheParticipationPage(): void
    {
        $owner = $this->ownerWithHospital();

        $step = $this->step($this->catalog->buildStepsForUser($owner, [OnboardingStepKey::VerifyOwnClinic->value => true]), OnboardingStepKey::ChooseSubmissionRhythm);

        self::assertSame(3, $step->position);
        self::assertTrue($step->isActionable);
        self::assertFalse($step->isCompleted);
        self::assertTrue($step->canMarkComplete, 'the rhythm is optional, so the step can be marked done by hand');
        self::assertSame(sprintf('/hospitals/%d/edit/participation', $this->firstHospitalId($owner)), $step->actionUrl);
    }

    public function testTheRhythmStepCompletesOnceTheHospitalHasARhythm(): void
    {
        $owner = $this->ownerWithHospital();
        $owner->getHospitals()->first()?->setSubmissionRhythm(SubmissionRhythm::Monthly);

        $step = $this->step($this->catalog->buildStepsForUser($owner, [OnboardingStepKey::VerifyOwnClinic->value => true]), OnboardingStepKey::ChooseSubmissionRhythm);

        self::assertTrue($step->isCompleted);
        self::assertTrue($step->isAutoCompleted);
    }

    public function testOwnerOfSeveralHospitalsChoosesTheRhythmUnderMyHospitals(): void
    {
        $owner = $this->ownerWithHospital();
        HospitalFactory::createOne(['owner' => $owner, 'createdBy' => $owner, 'submissionRhythm' => SubmissionRhythm::Yearly]);

        $step = $this->step($this->catalog->buildStepsForUser($owner, [OnboardingStepKey::VerifyOwnClinic->value => true]), OnboardingStepKey::ChooseSubmissionRhythm);

        self::assertFalse($step->isCompleted, 'one hospital still has no rhythm');
        self::assertSame('/hospitals', $step->actionUrl);
    }

    public function testGranteeWithoutOwnHospitalGetsNoRhythmStep(): void
    {
        $grantee = $this->participant();
        HospitalAccessGrantFactory::createOne([
            'hospital' => $this->otherHospital('Granted Hospital'),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
        ]);

        $steps = $this->catalog->buildStepsForUser($grantee, []);

        self::assertSame(['request_clinic_access', 'verify_own_clinic', 'start_first_import', 'view_explore_data', 'view_overview_statistics'], array_keys($this->actionable($steps)));
        self::assertSame([1, 2, 3, 4, 5], array_map(static fn (OnboardingStepView $step): int => $step->position, $steps));
    }

    public function testGranteeWithViewOnlyMayVerifyTheHospitalButNotImport(): void
    {
        $owner = $this->participant();
        $grantee = $this->participant();
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => $owner]),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        $steps = $this->catalog->buildStepsForUser($grantee, [OnboardingStepKey::VerifyOwnClinic->value => true]);

        self::assertSame([
            'request_clinic_access' => null,
            'verify_own_clinic' => '/explore/hospital',
            'start_first_import' => null,
            'view_explore_data' => null,
            'view_overview_statistics' => null,
        ], $this->actionUrls($steps));
    }

    public function testAccessGrantWithoutOwnershipCountsAsClinicAccess(): void
    {
        $owner = $this->participant();
        $grantee = $this->participant();
        HospitalAccessGrantFactory::createOne([
            'hospital' => HospitalFactory::createOne(['owner' => $owner]),
            'user' => $grantee,
            'permissions' => HospitalPermissionMask::fromPermissions([HospitalPermission::View]),
            'createdBy' => $owner,
        ]);

        $state = $this->catalog->resolveClinicAccessState($grantee);

        self::assertSame(ClinicAccessStatus::Granted, $state->status);
    }

    public function testParticipantWithoutRequestIsAskedToSendOne(): void
    {
        $user = $this->participant();

        $step = $this->requestStep($user);

        self::assertSame(ClinicAccessStatus::NoRequest, $step->clinicAccess?->status);
        self::assertSame('/hospitals/requests/new', $step->actionUrl);
        self::assertNull($step->actionLabel);
        self::assertNull($step->secondaryActionUrl);
        self::assertFalse($step->canMarkComplete);
    }

    public function testPendingRequestLinksToTheRequest(): void
    {
        $user = $this->participant();
        $request = $this->storeRequest($user, $this->otherHospital('St. Example'), '2026-11-20');

        $step = $this->requestStep($user);

        self::assertSame(ClinicAccessStatus::Pending, $step->clinicAccess?->status);
        self::assertSame('St. Example', $step->clinicAccess->hospitalLabel);
        self::assertTrue($step->isActionable);
        self::assertFalse($step->isCompleted);
        self::assertFalse($step->canMarkComplete);
        self::assertSame('/hospitals/requests#request-'.$request->getPublicIdString(), $step->actionUrl);
        self::assertSame('onboarding.steps.request_clinic_access.pending.description', $step->description->getMessage());
        self::assertSame(['hospital' => 'St. Example'], $step->description->getParameters());
        self::assertNull($step->secondaryActionUrl);
    }

    public function testRejectedRequestLinksToTheRequestAndToANewOne(): void
    {
        $user = $this->participant();
        $request = $this->storeRequest($user, $this->otherHospital('St. Example'), '2026-11-20');
        $request->reject(UserFactory::new()->asAdmin()->create(), 'Wrong hospital', new \DateTimeImmutable('2026-11-21'));
        $this->entityManager()->flush();

        $step = $this->requestStep($user);

        self::assertSame(ClinicAccessStatus::Rejected, $step->clinicAccess?->status);
        self::assertSame('/hospitals/requests#request-'.$request->getPublicIdString(), $step->actionUrl);
        self::assertSame('/hospitals/requests/new', $step->secondaryActionUrl);
        self::assertSame('onboarding.steps.request_clinic_access.rejected.description', $step->description->getMessage());
    }

    public function testPendingRequestWinsOverANewerRejectedOne(): void
    {
        $user = $this->participant();
        $pending = $this->storeRequest($user, $this->otherHospital('Pending Hospital'), '2026-11-10');
        $rejected = $this->storeRequest($user, $this->otherHospital('Rejected Hospital'), '2026-11-20');
        $rejected->reject(UserFactory::new()->asAdmin()->create(), null, new \DateTimeImmutable('2026-11-21'));
        $this->entityManager()->flush();

        $state = $this->catalog->resolveClinicAccessState($user);

        self::assertSame(ClinicAccessStatus::Pending, $state->status);
        self::assertSame('Pending Hospital', $state->hospitalLabel);
        self::assertStringEndsWith('#request-'.$pending->getPublicIdString(), (string) $state->requestUrl);
    }

    public function testWithdrawnRequestCountsAsNoRequest(): void
    {
        $user = $this->participant();
        $request = $this->storeRequest($user, $this->otherHospital('Withdrawn Hospital'), '2026-11-20');
        $request->withdraw(new \DateTimeImmutable('2026-11-21'));
        $this->entityManager()->flush();

        $state = $this->catalog->resolveClinicAccessState($user);

        self::assertSame(ClinicAccessStatus::NoRequest, $state->status);
    }

    public function testRequestForAHospitalNotInTheListShowsTheEnteredName(): void
    {
        $user = $this->participant();
        $this->storeRequest($user, null, '2026-11-20', 'Unlisted Clinic');

        $state = $this->catalog->resolveClinicAccessState($user);

        self::assertSame('Unlisted Clinic', $state->hospitalLabel);
    }

    private function participant(): User
    {
        return UserFactory::createOne(['roles' => ['ROLE_USER', 'ROLE_PARTICIPANT']]);
    }

    private function ownerWithHospital(): User
    {
        $owner = $this->participant();
        $state = StateFactory::createOne(['createdBy' => $owner]);
        HospitalFactory::createOne([
            'createdBy' => $owner,
            'dispatchArea' => DispatchAreaFactory::createOne(['createdBy' => $owner, 'state' => $state]),
            'owner' => $owner,
            'state' => $state,
        ]);

        return $owner;
    }

    /**
     * @param list<OnboardingStepView> $steps
     */
    private function step(array $steps, OnboardingStepKey $key): OnboardingStepView
    {
        foreach ($steps as $step) {
            if ($step->key === $key) {
                return $step;
            }
        }

        self::fail(sprintf('No step "%s".', $key->value));
    }

    private function firstHospitalId(User $owner): int
    {
        return (int) $owner->getHospitals()->first()?->getId();
    }

    private function requestStep(User $user): OnboardingStepView
    {
        return $this->catalog->buildStepsForUser($user, [])[0];
    }

    /**
     * @param list<OnboardingStepView> $steps
     *
     * @return array<string, bool>
     */
    private function actionable(array $steps): array
    {
        return array_combine(
            array_map(static fn (OnboardingStepView $step): string => $step->key->value, $steps),
            array_map(static fn (OnboardingStepView $step): bool => $step->isActionable, $steps),
        );
    }

    /**
     * @param list<OnboardingStepView> $steps
     *
     * @return array<string, ?string>
     */
    private function actionUrls(array $steps): array
    {
        return array_combine(
            array_map(static fn (OnboardingStepView $step): string => $step->key->value, $steps),
            array_map(static fn (OnboardingStepView $step): ?string => $step->actionUrl, $steps),
        );
    }

    /**
     * A hospital owned by someone else; the factory would otherwise pick any existing user as owner.
     */
    private function otherHospital(string $name): Hospital
    {
        return HospitalFactory::createOne(['name' => $name, 'owner' => UserFactory::createOne()]);
    }

    private function storeRequest(User $user, ?Hospital $hospital, string $createdAt, ?string $hospitalName = null): HospitalAssignmentRequest
    {
        $request = new HospitalAssignmentRequest($user, $hospital, $hospitalName, HospitalAssignmentReason::DataSubmission, null, null, new \DateTimeImmutable($createdAt));
        $this->entityManager()->persist($request);
        $this->entityManager()->flush();

        return $request;
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
