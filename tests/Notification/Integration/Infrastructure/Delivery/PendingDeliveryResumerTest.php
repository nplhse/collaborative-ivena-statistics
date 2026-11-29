<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Delivery;

use App\Notification\Application\Message\DeliverNotificationMessage;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryQueue;
use App\Notification\Infrastructure\Delivery\PendingDeliveryResumer;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Messenger\RecordingMessageBus;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\MockClock;

/**
 * Stored pending deliveries are resumed whatever their age (the 24-hour window only limits the rebuilding of
 * business events); younger than 15 minutes they are left to the running job. The clock stands at
 * 2026-10-23 08:00:00.
 */
final class PendingDeliveryResumerTest extends DatabaseKernelTestCase
{
    private RecordingMessageBus $bus;

    private NotificationTestState $state;

    protected function setUp(): void
    {
        $this->bus = new RecordingMessageBus();
        $this->state = new NotificationTestState(self::getContainer()->get(Connection::class));
    }

    public function testResumesPendingDeliveriesOlderThanFifteenMinutesOldestFirst(): void
    {
        $twoDaysOld = $this->delivery('pending', '2026-10-21 07:00:00');
        $twentyMinutesOld = $this->delivery('pending', '2026-10-23 07:40:00');
        $this->delivery('pending', '2026-10-23 07:50:00');

        $resumed = $this->resumer()->resume();

        self::assertSame(2, $resumed);
        self::assertEquals([new DeliverNotificationMessage($twoDaysOld), new DeliverNotificationMessage($twentyMinutesOld)], $this->bus->messages);
    }

    public function testDeliveriesThatAreNotPendingStayAlone(): void
    {
        $this->delivery('queued', '2026-10-20 07:00:00');
        $this->delivery('sent', '2026-10-20 07:00:00');
        $this->delivery('failed', '2026-10-20 07:00:00');

        $resumed = $this->resumer()->resume();

        self::assertSame(0, $resumed);
    }

    public function testResumingCreatesNoNotification(): void
    {
        $this->delivery('pending', '2026-10-21 07:00:00');
        $connection = self::getContainer()->get(Connection::class);
        $before = (int) $connection->fetchOne('SELECT COUNT(*) FROM notification');

        $this->resumer()->resume();

        self::assertSame($before, (int) $connection->fetchOne('SELECT COUNT(*) FROM notification'));
    }

    private function resumer(): PendingDeliveryResumer
    {
        return new PendingDeliveryResumer(
            new NotificationDeliveryQueue(self::getContainer()->get(Connection::class), $this->bus),
            new MockClock('2026-10-23 08:00:00'),
        );
    }

    private function delivery(string $status, string $createdAt): int
    {
        return $this->state->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), $status, $createdAt);
    }
}
