<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Notification;

use App\Allocation\Application\Event\HospitalDataRemovalFinished;
use App\Allocation\Domain\Entity\Hospital;
use App\Notification\Application\Contract\NotificationPublisherInterface;
use App\Notification\Application\Publishing\NotificationAction;
use App\Notification\Application\Publishing\NotificationRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Tells the person who started the removal of a hospital's data that it finished or failed
 * (`hospital_data_removal.finished`, #1539), with a link to the page that shows the steps.
 *
 * The notification refers to the run, not to the hospital: the removal deletes the notifications that refer to the
 * hospital, and a retry after a failure must not take the earlier message with it.
 *
 * @psalm-suppress UnusedClass Registered as an event listener.
 */
#[AsEventListener(event: HospitalDataRemovalFinished::class, method: 'onFinished')]
final readonly class HospitalDataRemovalNotificationSubscriber
{
    public const string RUN_ROUTE = 'app_hospital_data_removal_run';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private NotificationPublisherInterface $publisher,
    ) {
    }

    public function onFinished(HospitalDataRemovalFinished $event): void
    {
        if (null === $event->requestedByUserId) {
            return;
        }

        $outcome = $event->succeeded ? 'completed' : 'failed';
        $this->publisher->publish(new NotificationRequest(
            type: HospitalDataRemovalFinishedNotification::TYPE,
            recipientUserIds: [$event->requestedByUserId],
            deduplicationKey: \sprintf('%s:%d:%s', HospitalDataRemovalFinishedNotification::TYPE, $event->runId, $outcome),
            parameters: [
                'hospitalName' => (string) $this->entityManager->find(Hospital::class, $event->hospitalId)?->getName(),
                'outcome' => $outcome,
            ],
            action: new NotificationAction(self::RUN_ROUTE, ['id' => $event->runId]),
            metadata: ['reference' => \sprintf('hospital_data_removal_run:%d', $event->runId)],
        ));
    }
}
