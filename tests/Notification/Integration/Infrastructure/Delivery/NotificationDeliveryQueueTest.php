<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Delivery;

use App\Notification\Application\Message\DeliverNotificationMessage;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryQueue;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Messenger\RecordingMessageBus;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;

final class NotificationDeliveryQueueTest extends DatabaseKernelTestCase
{
    public function testEachRunResumesABoundedBatchOldestFirst(): void
    {
        $state = new NotificationTestState(self::getContainer()->get(Connection::class));
        $oldest = $state->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), 'pending', '2026-10-20 07:00:00');
        $middle = $state->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), 'pending', '2026-10-21 07:00:00');
        $state->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), 'pending', '2026-10-22 07:00:00');
        $bus = new RecordingMessageBus();

        $dispatched = new NotificationDeliveryQueue(self::getContainer()->get(Connection::class), $bus)->redispatchPendingCreatedBefore(new \DateTimeImmutable('2026-10-23 08:00:00'), 2);

        self::assertSame(2, $dispatched);
        self::assertEquals([new DeliverNotificationMessage($oldest), new DeliverNotificationMessage($middle)], $bus->messages, 'newer deliveries never push out older ones');
    }
}
