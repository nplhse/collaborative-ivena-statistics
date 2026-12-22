<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Integration\Application;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Onboarding\Application\Dto\OnboardingCardView;
use App\Onboarding\Application\Dto\OnboardingStepView;
use App\Onboarding\Application\OnboardingProgressService;
use App\Onboarding\Domain\Entity\UserOnboardingStep;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Infrastructure\Repository\UserOnboardingStepRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The onboarding has five steps; an owner's request step is completed through the hospital.
 */
final class OnboardingProgressServiceTest extends DatabaseKernelTestCase
{
    public function testRequestStepCannotBeMarkedComplete(): void
    {
        $user = $this->participant();

        $this->expectException(AccessDeniedHttpException::class);

        $this->service()->markCompleted($user, OnboardingStepKey::RequestClinicAccess);
    }

    public function testLockedStepCannotBeMarkedComplete(): void
    {
        $owner = $this->ownerWithHospital();

        $this->expectException(AccessDeniedHttpException::class);

        $this->service()->markCompleted($owner, OnboardingStepKey::StartFirstImport);
    }

    public function testAvailableStepIsStored(): void
    {
        $owner = $this->ownerWithHospital();

        $this->service()->markCompleted($owner, OnboardingStepKey::VerifyOwnClinic);

        self::assertSame(['verify_own_clinic'], array_keys($this->steps()->findCompletedByUserIndexed($owner)));
    }

    public function testMarkingAStoredStepAgainKeepsOneEntry(): void
    {
        $owner = $this->ownerWithHospital();
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::VerifyOwnClinic));

        $this->service()->markCompleted($owner, OnboardingStepKey::VerifyOwnClinic);

        self::assertCount(1, $this->steps()->findCompletedByUser($owner));
    }

    public function testUsersWithoutTheParticipantRoleGetNoCard(): void
    {
        $user = UserFactory::createOne(['roles' => ['ROLE_USER']]);

        $card = $this->service()->buildCardForUser($user);

        self::assertNull($card);
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('administratorRoles')]
    public function testAdministratorsGetTheCardThroughTheRoleHierarchy(array $roles): void
    {
        $admin = UserFactory::createOne(['roles' => $roles]);

        $card = $this->service()->buildCardForUser($admin);

        self::assertInstanceOf(OnboardingCardView::class, $card);
        self::assertSame(5, $card->totalCount);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function administratorRoles(): iterable
    {
        yield 'admin without stored participant role' => [['ROLE_USER', 'ROLE_ADMIN']];
        yield 'admin with stored participant role' => [['ROLE_USER', 'ROLE_ADMIN', 'ROLE_PARTICIPANT']];
    }

    public function testCardOfAParticipantWithoutHospitalShowsNoProgress(): void
    {
        $user = $this->participant();

        $card = $this->service()->buildCardForUser($user);

        self::assertInstanceOf(OnboardingCardView::class, $card);
        self::assertSame([0, 5, 0], [$card->completedCount, $card->totalCount, $card->progressPercent]);
    }

    public function testCardSplitsCompletedAndOpenSteps(): void
    {
        $owner = $this->ownerWithHospital();
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::VerifyOwnClinic));

        $card = $this->service()->buildCardForUser($owner);

        self::assertInstanceOf(OnboardingCardView::class, $card);
        self::assertSame([2, 6, 33], [$card->completedCount, $card->totalCount, $card->progressPercent]);
        self::assertSame(['request_clinic_access', 'verify_own_clinic'], $this->keys($card->completedSteps));
        self::assertSame(['choose_submission_rhythm', 'start_first_import', 'view_explore_data', 'view_overview_statistics'], $this->keys($card->openSteps));
    }

    public function testOwnerCanMarkTheRhythmStepDoneWithoutChoosingARhythm(): void
    {
        $owner = $this->ownerWithHospital();
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::VerifyOwnClinic));

        $this->service()->markCompleted($owner, OnboardingStepKey::ChooseSubmissionRhythm);
        $card = $this->service()->buildCardForUser($owner);

        self::assertInstanceOf(OnboardingCardView::class, $card);
        self::assertSame(['request_clinic_access', 'verify_own_clinic', 'choose_submission_rhythm'], $this->keys($card->completedSteps));
        self::assertSame('start_first_import', $card->openSteps[0]->key->value);
        self::assertTrue($card->openSteps[0]->isActionable);
    }

    public function testNoCardOnceEveryStepIsDone(): void
    {
        $owner = $this->ownerWithHospital();
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::VerifyOwnClinic));
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::StartFirstImport));
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::ViewExploreData));
        $this->steps()->save(new UserOnboardingStep($owner, OnboardingStepKey::ViewOverviewStatistics));

        $card = $this->service()->buildCardForUser($owner);

        self::assertNull($card);
    }

    private function service(): OnboardingProgressService
    {
        return self::getContainer()->get(OnboardingProgressService::class);
    }

    private function steps(): UserOnboardingStepRepository
    {
        return self::getContainer()->get(UserOnboardingStepRepository::class);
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
     *
     * @return list<string>
     */
    private function keys(array $steps): array
    {
        return array_map(static fn (OnboardingStepView $step): string => $step->key->value, $steps);
    }
}
