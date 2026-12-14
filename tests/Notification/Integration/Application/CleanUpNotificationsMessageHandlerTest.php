<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Application;

use App\Notification\Application\Message\CleanUpNotificationsMessage;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;

final class CleanUpNotificationsMessageHandlerTest extends DatabaseKernelTestCase
{
    public function testScheduledMessageRunsTheRetention(): void
    {
        $removed = NotificationFactory::createOne();
        new NotificationTestState(self::getContainer()->get(Connection::class))->markRemoved($removed, new \DateTimeImmutable('2026-10-21 11:00:00'));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new CleanUpNotificationsMessage());

        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification'));
    }
}
