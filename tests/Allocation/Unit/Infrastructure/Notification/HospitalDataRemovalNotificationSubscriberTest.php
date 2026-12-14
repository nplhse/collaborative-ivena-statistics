<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Notification;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Notification\HospitalDataRemovalFinishedNotification;
use App\Allocation\Infrastructure\Notification\HospitalDataRemovalNotificationSubscriber;
use App\Notification\Application\Contract\NotificationPublisherInterface;
use App\Notification\Application\Publishing\NotificationAction;
use App\Notification\Application\Publishing\NotificationRequest;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;

/**
 * The person who started a removal of hospital data hears how it ended (#1539); the notification refers to the run.
 */
final class HospitalDataRemovalNotificationSubscriberTest extends TestCase
{
    /** @var list<NotificationRequest> */
    private array $published = [];

    public function testTheStarterIsToldThatTheRemovalFinished(): void
    {
        $this->subscriber()->onFinished(new HospitalDataRemovalFinished(7, 3, 42, true));

        self::assertEquals([new NotificationRequest(
            type: 'hospital_data_removal.finished',
            recipientUserIds: [42],
            deduplicationKey: 'hospital_data_removal.finished:7:completed',
            parameters: ['hospitalName' => 'Klinikum A', 'outcome' => 'completed'],
            action: new NotificationAction('app_hospital_data_removal_run', ['id' => 7]),
            metadata: ['reference' => 'hospital_data_removal_run:7'],
        )], $this->published);
    }

    public function testAFailureIsAnotherNotificationThanTheLaterSuccess(): void
    {
        $this->subscriber()->onFinished(new HospitalDataRemovalFinished(7, 3, 42, false));

        self::assertCount(1, $this->published);
        self::assertSame('hospital_data_removal.finished:7:failed', $this->published[0]->deduplicationKey);
        self::assertSame('failed', $this->published[0]->parameters['outcome']);
    }

    public function testNobodyIsToldWithoutAStarter(): void
    {
        $this->subscriber()->onFinished(new HospitalDataRemovalFinished(7, 3, null, true));

        self::assertSame([], $this->published);
    }

    public function testASuccessIsGreenAndAFailureRed(): void
    {
        self::assertSame(
            ['success', 'danger'],
            [
                HospitalDataRemovalFinishedNotification::emailTone(['outcome' => 'completed']),
                HospitalDataRemovalFinishedNotification::emailTone(['outcome' => 'failed']),
            ],
        );
    }

    private function subscriber(): HospitalDataRemovalNotificationSubscriber
    {
        $hospital = new Hospital();
        $hospital->setName('Klinikum A');
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturn($hospital);

        $publisher = $this->createStub(NotificationPublisherInterface::class);
        $publisher->method('publish')->willReturnCallback(function (NotificationRequest $request): void {
            $this->published[] = $request;
        });

        return new HospitalDataRemovalNotificationSubscriber($entityManager, $publisher);
    }
}
