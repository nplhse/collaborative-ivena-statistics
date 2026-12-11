<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Hospital;

use App\Allocation\Application\Hospital\AssignmentRequest\HospitalAssignmentRequestRefused;
use App\Allocation\Application\Hospital\AssignmentRequest\HospitalAssignmentRequestService;
use App\Allocation\Application\Hospital\AssignmentRequest\HospitalAssignmentRequestSubmission;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalAssignmentRequest;
use App\Allocation\Domain\Enum\HospitalAssignmentReason;
use App\Allocation\Domain\Enum\HospitalAssignmentRequestStatus;
use App\Allocation\Infrastructure\Factory\HospitalAccessGrantFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Repository\HospitalAssignmentRequestRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Submitting and withdrawing hospital assignment requests (#975, #1348). The form and its validation are tested in
 * HospitalAssignmentRequestControllerTest.
 */
#[ResetDatabase]
final class HospitalAssignmentRequestServiceTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private User $requester;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-12-04 10:15:00');
        self::bootKernel();
        $this->requester = UserFactory::new()->asParticipant()->create(['username' => 'requesting-participant']);
    }

    public function testARequestForAListedHospitalIsStoredAsPending(): void
    {
        $hospital = $this->hospital();

        $this->service()->submit($this->requester, $this->submission($hospital, comment: 'I upload the monthly exports.'), 'en');

        $request = $this->onlyRequest();
        self::assertSame(
            [$hospital->getId(), HospitalAssignmentRequestStatus::Pending, 'I upload the monthly exports.', null],
            [$request->getHospital()?->getId(), $request->getStatus(), $request->getComment(), $request->getUploadAuthorityConfirmedAt()],
        );
    }

    public function testTheUploadAuthorityIsConfirmedAtTheTimeOfTheRequest(): void
    {
        $this->service()->submit($this->requester, $this->submission($this->hospital(), uploadAuthority: true), 'en');

        self::assertSame('2026-12-04 10:15', $this->onlyRequest()->getUploadAuthorityConfirmedAt()?->format('Y-m-d H:i'));
    }

    public function testTheUploadAuthorityKeepsTheLanguageTheFormWasShownIn(): void
    {
        $this->service()->submit($this->requester, $this->submission($this->hospital(), uploadAuthority: true), 'de');

        self::assertSame('de', $this->onlyRequest()->getUploadAuthorityLocale());
    }

    public function testWithoutTheUploadAuthorityNoLanguageIsStored(): void
    {
        $this->service()->submit($this->requester, $this->submission($this->hospital()), 'de');

        self::assertNull($this->onlyRequest()->getUploadAuthorityLocale());
    }

    public function testAHospitalThatIsNotListedIsRequestedByName(): void
    {
        $this->service()->submit($this->requester, $this->submission(null, name: 'Kreisklinik Nirgendwo'), 'en');

        $request = $this->onlyRequest();
        self::assertSame([null, 'Kreisklinik Nirgendwo'], [$request->getHospital(), $request->getRequestedHospitalName()]);
    }

    public function testAHospitalTheRequesterCanAlreadySeeIsRefused(): void
    {
        $hospital = $this->hospital();
        HospitalAccessGrantFactory::createOne(['user' => $this->requester, 'permissions' => 1, 'hospital' => $hospital]);

        $this->assertRefused(HospitalAssignmentRequestRefused::ALREADY_ASSIGNED, fn () => $this->service()->submit($this->requester, $this->submission($hospital), 'en'));
        self::assertSame([], $this->requests());
    }

    public function testASecondPendingRequestForTheSameHospitalIsRefused(): void
    {
        $hospital = $this->hospital();
        $this->service()->submit($this->requester, $this->submission($hospital), 'en');

        $this->assertRefused(HospitalAssignmentRequestRefused::ALREADY_PENDING, fn () => $this->service()->submit($this->requester, $this->submission($hospital), 'en'));
        self::assertCount(1, $this->requests());
    }

    public function testTheRequesterWithdrawsAPendingRequest(): void
    {
        $request = $this->storedRequest($this->requester);

        $this->service()->withdraw($this->requester, $request);

        self::assertSame(HospitalAssignmentRequestStatus::Withdrawn, $this->onlyRequest()->getStatus());
    }

    public function testRequestsOfOtherUsersCannotBeWithdrawn(): void
    {
        $request = $this->storedRequest(UserFactory::new()->asParticipant()->create(['username' => 'other-participant']));

        $this->assertRefused(HospitalAssignmentRequestRefused::NOT_OWN, fn () => $this->service()->withdraw($this->requester, $request));
        self::assertTrue($this->onlyRequest()->isPending());
    }

    public function testAWithdrawnRequestCannotBeWithdrawnAgain(): void
    {
        $request = $this->storedRequest($this->requester);
        $this->service()->withdraw($this->requester, $request);

        $this->assertRefused(HospitalAssignmentRequestRefused::NOT_PENDING, fn () => $this->service()->withdraw($this->requester, $request));
    }

    /**
     * @param \Closure(): void $action
     */
    private function assertRefused(string $reason, \Closure $action): void
    {
        try {
            $action();
        } catch (HospitalAssignmentRequestRefused $refused) {
            self::assertSame($reason, $refused->reason);

            return;
        }

        self::fail('The request was not refused.');
    }

    private function submission(?Hospital $hospital, ?string $name = null, ?string $comment = null, bool $uploadAuthority = false): HospitalAssignmentRequestSubmission
    {
        $submission = new HospitalAssignmentRequestSubmission();
        $submission->hospital = $hospital;
        $submission->hospitalName = $name;
        $submission->reason = HospitalAssignmentReason::DataSubmission;
        $submission->comment = $comment;
        $submission->uploadAuthority = $uploadAuthority;

        return $submission;
    }

    /**
     * A hospital owned by someone else; the factory would otherwise pick any existing user as owner.
     */
    private function hospital(): Hospital
    {
        return HospitalFactory::createOne(['name' => 'Klinikum Süd', 'owner' => UserFactory::createOne(['username' => 'hospital-owner'])]);
    }

    private function storedRequest(User $requester): HospitalAssignmentRequest
    {
        $request = new HospitalAssignmentRequest($requester, $this->hospital(), null, HospitalAssignmentReason::DataSubmission, null, null, new \DateTimeImmutable('2026-11-21 10:00'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($request);
        $entityManager->flush();

        return $request;
    }

    private function onlyRequest(): HospitalAssignmentRequest
    {
        $requests = $this->requests();
        self::assertCount(1, $requests);

        return $requests[0];
    }

    /**
     * @return list<HospitalAssignmentRequest>
     */
    private function requests(): array
    {
        /* @var list<HospitalAssignmentRequest> */
        return self::getContainer()->get(HospitalAssignmentRequestRepository::class)->findAll();
    }

    private function service(): HospitalAssignmentRequestService
    {
        return self::getContainer()->get(HospitalAssignmentRequestService::class);
    }
}
