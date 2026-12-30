<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Messenger;

use App\Shared\Infrastructure\Monitoring\Messenger\MessengerQueueAccess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MessengerQueueAccessTest extends TestCase
{
    #[TestWith(['doctrine://default'])]
    #[TestWith(['doctrine://default?auto_setup=0'])]
    #[TestWith(['doctrine://default?auto_setup=0&table_name=messenger_messages'])]
    public function testTheQueueTableOfTheApplicationIsReadable(string $dsn): void
    {
        self::assertTrue(new MessengerQueueAccess($dsn)->isReadable());
    }

    #[TestWith(['redis://localhost:6379/messages'])]
    #[TestWith(['amqp://guest:guest@localhost:5672/%2f/messages'])]
    #[TestWith(['doctrine://other?auto_setup=0'], 'another connection')]
    #[TestWith(['doctrine://default?table_name=other_messages'], 'another table')]
    #[TestWith([''], 'not set')]
    public function testQueuesOutsideThatTableAreNotReadable(string $dsn): void
    {
        self::assertFalse(new MessengerQueueAccess($dsn)->isReadable());
    }
}
