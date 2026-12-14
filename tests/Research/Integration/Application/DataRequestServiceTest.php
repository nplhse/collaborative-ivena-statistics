<?php

declare(strict_types=1);

namespace App\Tests\Research\Integration\Application;

use App\Research\Application\DataRequest\DataRequestDraft;
use App\Research\Application\DataRequest\DataRequestRefused;
use App\Research\Application\DataRequest\DataRequestService;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Enum\DataRequestStatus;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The applicant's steps on a data extract request through the state machine, and the steps the service refuses
 * (ADR 045). The rules of versions are in the entity tests.
 */
#[ResetDatabase]
final class DataRequestServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    /**
     * Steps of another participant on someone else's draft.
     *
     * @return iterable<string, array{\Closure(DataRequestService, User, DataRequest): void}>
     */
    public static function stepsOfOthers(): iterable
    {
        yield 'change' => [static function (DataRequestService $service, User $other, DataRequest $request): void {
            $service->updateDraft($other, $request, self::draft('Changed'));
        }];
        yield 'submit' => [static function (DataRequestService $service, User $other, DataRequest $request): void {
            $service->submit($other, $request);
        }];
        yield 'withdraw' => [static function (DataRequestService $service, User $other, DataRequest $request): void {
            $service->withdraw($other, $request);
        }];
    }

    /**
     * @return iterable<string, array{\Closure(DataRequestService, User, DataRequest): void}>
     */
    public static function stepsAfterTheWithdrawal(): iterable
    {
        yield 'withdraw again' => [static function (DataRequestService $service, User $applicant, DataRequest $request): void {
            $service->withdraw($applicant, $request);
        }];
        yield 'submit' => [static function (DataRequestService $service, User $applicant, DataRequest $request): void {
            $service->submit($applicant, $request);
        }];
    }

    public function testTheApplicantChangesADraft(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->service()->createDraft($applicant, self::draft('First title'));

        $this->service()->updateDraft($applicant, $request, self::draft('Second title'));

        self::assertSame('Second title', $request->getCurrentVersion()->getTitle());
    }

    public function testTheApplicantSubmitsADraft(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-25 12:00:00'));
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->service()->createDraft($applicant, self::draft('Title'));

        $this->service()->submit($applicant, $request);

        self::assertSame(DataRequestStatus::Submitted, $request->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 12:00:00'), $request->getCurrentVersion()->getSubmittedAt());
    }

    /**
     * @param \Closure(DataRequestService, User, DataRequest): void $step
     */
    #[DataProvider('stepsOfOthers')]
    public function testOthersCannotTakeTheApplicantsSteps(\Closure $step): void
    {
        $request = $this->service()->createDraft(UserFactory::new()->asParticipant()->create(), self::draft('Title'));
        $other = UserFactory::new()->asParticipant()->create();

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_OWN));

        $step($this->service(), $other, $request);
    }

    public function testASubmittedVersionCannotChange(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NOT_EDITABLE));

        $this->service()->updateDraft($applicant, $request, self::draft('Changed'));
    }

    public function testAReturnedRequestIsNotSubmittedWithoutANewVersion(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);
        $request->setMarking('returned');

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::NEW_VERSION_NEEDED));

        $this->service()->submit($applicant, $request);
    }

    public function testAChangeToAReturnedRequestStartsTheNextVersion(): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->submitted($applicant);
        $request->setMarking('returned');

        $this->service()->updateDraft($applicant, $request, self::draft('Changed'));

        self::assertCount(2, $request->getVersions());
        self::assertSame('Title', $request->getVersions()[0]->getTitle());
        self::assertSame('Changed', $request->getCurrentVersion()->getTitle());
    }

    public function testTheApplicantWithdrawsADraft(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-11-25 10:00:00'));
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->service()->createDraft($applicant, self::draft('Title'));

        $this->service()->withdraw($applicant, $request);

        self::assertSame(DataRequestStatus::Withdrawn, $request->getStatus());
        self::assertEquals(new \DateTimeImmutable('2026-11-25 10:00:00'), $request->getClosedAt());
    }

    /**
     * @param \Closure(DataRequestService, User, DataRequest): void $step
     */
    #[DataProvider('stepsAfterTheWithdrawal')]
    public function testAWithdrawnRequestTakesNoFurtherStep(\Closure $step): void
    {
        $applicant = UserFactory::new()->asParticipant()->create();
        $request = $this->service()->createDraft($applicant, self::draft('Title'));
        $this->service()->withdraw($applicant, $request);

        $this->expectExceptionObject(new DataRequestRefused(DataRequestRefused::TRANSITION_BLOCKED));

        $step($this->service(), $applicant, $request);
    }

    private function submitted(User $applicant): DataRequest
    {
        $request = $this->service()->createDraft($applicant, self::draft('Title'));
        $this->service()->submit($applicant, $request);

        return $request;
    }

    private static function draft(string $title): DataRequestDraft
    {
        $draft = new DataRequestDraft();
        $draft->title = $title;
        $draft->summary = 'Summary';
        $draft->institution = 'University';
        $draft->purpose = 'Purpose';
        $draft->periodFrom = new \DateTimeImmutable('2024-01-01');
        $draft->periodTo = new \DateTimeImmutable('2024-12-31');
        $draft->population = 'All allocations';
        $draft->variables = 'Month';
        $draft->granularity = 'Month';
        $draft->recipients = 'Team';
        $draft->description = 'Description';
        $draft->dataNeeds = 'Data needs';
        $draft->responsiblePersons = 'Dr. A';
        $draft->conflictsOfInterest = 'none';
        $draft->ethics = 'Not needed';

        return $draft;
    }

    private function service(): DataRequestService
    {
        return self::getContainer()->get(DataRequestService::class);
    }
}
