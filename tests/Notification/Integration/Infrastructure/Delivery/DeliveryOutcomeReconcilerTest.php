<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Delivery;

use App\Notification\Application\Event\NotificationDeliveryFailed;
use App\Notification\Application\Event\NotificationDeliverySent;
use App\Notification\Infrastructure\Delivery\DeliveryOutcomeReconciler;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryAnnouncer;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Repeats the outcome events of deliveries that finished inside the range; nothing is sent again (ADR 016,
 * "Recovery"). The range is 2026-10-23 06:00 to 08:00.
 */
final class DeliveryOutcomeReconcilerTest extends DatabaseKernelTestCase
{
    /** @var list<string> "sent:<id>" or "failed:<id>:<reason>" in dispatch order */
    private array $events = [];

    private NotificationTestState $state;

    protected function setUp(): void
    {
        $this->state = new NotificationTestState(self::getContainer()->get(Connection::class));
    }

    public function testAnnouncesSentAndFailedDeliveriesOfTheRangeInTheirOrder(): void
    {
        $failed = $this->delivery('failed', '2026-10-23 06:30:00', 'transport_failed');
        $sent = $this->delivery('sent', '2026-10-23 07:00:00');

        $announced = $this->reconciler()->reconcile(new \DateTimeImmutable('2026-10-23 06:00:00'), new \DateTimeImmutable('2026-10-23 08:00:00'));

        self::assertSame(2, $announced);
        self::assertSame(['failed:'.$failed.':transport_failed', 'sent:'.$sent], $this->events);
    }

    public function testDeliveriesOutsideTheRangeOrStillOpenAreLeftAlone(): void
    {
        $this->delivery('sent', '2026-10-23 05:59:59');
        $this->delivery('sent', '2026-10-23 08:00:01');
        $this->delivery('pending', '2026-10-23 07:00:00');
        $this->delivery('queued', '2026-10-23 07:00:00');

        $announced = $this->reconciler()->reconcile(new \DateTimeImmutable('2026-10-23 06:00:00'), new \DateTimeImmutable('2026-10-23 08:00:00'));

        self::assertSame(0, $announced);
    }

    public function testAFailureWithoutAKnownReasonIsAnnouncedAsAFailedJob(): void
    {
        $failed = $this->delivery('failed', '2026-10-23 07:00:00', null);

        $this->reconciler()->reconcile(new \DateTimeImmutable('2026-10-23 06:00:00'), new \DateTimeImmutable('2026-10-23 08:00:00'));

        self::assertSame(['failed:'.$failed.':delivery_job_failed'], $this->events);
    }

    private function reconciler(): DeliveryOutcomeReconciler
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(NotificationDeliverySent::class, function (NotificationDeliverySent $event): void {
            $this->events[] = 'sent:'.$event->deliveryId;
        });
        $dispatcher->addListener(NotificationDeliveryFailed::class, function (NotificationDeliveryFailed $event): void {
            $this->events[] = 'failed:'.$event->deliveryId.':'.$event->reasonCode;
        });
        $connection = self::getContainer()->get(Connection::class);

        return new DeliveryOutcomeReconciler($connection, new NotificationDeliveryAnnouncer($connection, $dispatcher), new NullLogger());
    }

    private function delivery(string $status, string $statusChangedAt, ?string $reason = null): int
    {
        $id = $this->state->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), $status, $statusChangedAt);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE notification_delivery SET reason_code = ? WHERE id = ?', [$reason, $id]);

        return $id;
    }
}
