<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Definition;

use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Definition\UnknownNotificationTypeException;
use App\Tests\Support\Notification\Invalid\MissingAttributeTestNotification;
use App\Tests\Support\Notification\Type\InAppTestNotification;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use PHPUnit\Framework\TestCase;

final class NotificationRegistryTest extends TestCase
{
    public function testGetReadsTheDefinitionFromTheAttribute(): void
    {
        $registry = new NotificationRegistry(['test.in_app' => InAppTestNotification::class]);

        $definition = $registry->get('test.in_app');

        self::assertSame('test.in_app', $definition->type);
    }

    public function testGetReturnsTheSameDefinitionOnEveryCall(): void
    {
        $registry = new NotificationRegistry(['test.in_app' => InAppTestNotification::class]);
        $first = $registry->get('test.in_app');

        $second = $registry->get('test.in_app');

        self::assertSame($first, $second);
    }

    public function testDefinitionsListsEveryRegisteredType(): void
    {
        $registry = new NotificationRegistry(['test.in_app' => InAppTestNotification::class, 'test.toast' => ToastTestNotification::class]);

        $types = array_map(static fn (NotificationDefinition $definition): string => $definition->type, $registry->definitions());

        self::assertSame(['test.in_app', 'test.toast'], $types);
    }

    public function testGetThrowsForUnknownType(): void
    {
        $this->expectException(UnknownNotificationTypeException::class);
        $this->expectExceptionMessageIsOrContains('Notification type "test.removed" is not registered.');

        new NotificationRegistry()->get('test.removed');
    }

    public function testGetThrowsWhenClassLostItsAttribute(): void
    {
        $this->expectException(UnknownNotificationTypeException::class);

        new NotificationRegistry(['test.lost' => MissingAttributeTestNotification::class])->get('test.lost');
    }
}
