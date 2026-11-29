<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Delivery;

use App\Notification\Application\Event\NotificationDeliveryFailed;
use App\Notification\Application\Event\NotificationDeliverySent;
use App\Notification\Domain\Entity\Notification;
use App\Notification\Domain\Enum\NotificationDeliveryFailureReason;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryAnnouncer;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class NotificationDeliveryAnnouncerTest extends DatabaseKernelTestCase
{
    /** @var list<object> */
    private array $events = [];

    private NotificationDeliveryAnnouncer $announcer;

    protected function setUp(): void
    {
        $dispatcher = new EventDispatcher();
        foreach ([NotificationDeliverySent::class, NotificationDeliveryFailed::class] as $event) {
            $dispatcher->addListener($event, function (object $event): void {
                $this->events[] = $event;
            });
        }
        $this->announcer = new NotificationDeliveryAnnouncer(self::getContainer()->get(Connection::class), $dispatcher);
    }

    public function testASentDeliveryIsAnnouncedWithItsNotification(): void
    {
        $notification = NotificationFactory::createOne(['type' => 'test.email', 'parameters' => ['importName' => 'Januar', 'rows' => 5]]);
        $deliveryId = $this->delivery($notification);

        $this->announcer->announceSent($deliveryId);

        self::assertEquals([new NotificationDeliverySent($deliveryId, (int) $notification->getId(), 'test.email', ['importName' => 'Januar', 'rows' => 5])], $this->events);
    }

    public function testAFailedDeliveryIsAnnouncedWithItsReason(): void
    {
        $notification = NotificationFactory::createOne(['type' => 'test.email', 'parameters' => []]);
        $deliveryId = $this->delivery($notification);

        $this->announcer->announceFailed($deliveryId, NotificationDeliveryFailureReason::TransportFailed);

        self::assertEquals([new NotificationDeliveryFailed($deliveryId, (int) $notification->getId(), 'test.email', [], 'transport_failed')], $this->events);
    }

    public function testADeliveryThatIsGoneAnnouncesNothing(): void
    {
        $this->announcer->announceSent(999_999);
        $this->announcer->announceFailed(999_999, NotificationDeliveryFailureReason::DeliveryJobFailed);

        self::assertSame([], $this->events);
    }

    private function delivery(Notification $notification): int
    {
        return new NotificationTestState(self::getContainer()->get(Connection::class))->addEmailDelivery($notification, 'sent');
    }
}
