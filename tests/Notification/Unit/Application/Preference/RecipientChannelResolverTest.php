<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Preference;

use App\Notification\Application\Contract\NotificationPreferenceStoreInterface;
use App\Notification\Application\Definition\NotificationDefinition;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Preference\NotificationChannelResolver;
use App\Notification\Application\Preference\NotificationPreferenceOverrides;
use App\Notification\Application\Preference\RecipientChannelResolver;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Tests\Support\Notification\Type\ToastTestNotification;
use PHPUnit\Framework\TestCase;

final class RecipientChannelResolverTest extends TestCase
{
    public function testResolvesTheTypeWithTheRecipientsStoredOverrides(): void
    {
        $store = $this->createMock(NotificationPreferenceStoreInterface::class);
        $store->expects(self::once())->method('overridesFor')
            ->with(7, self::callback(static fn (NotificationDefinition $definition): bool => 'test.toast' === $definition->type))
            ->willReturn(new NotificationPreferenceOverrides(typeOverrides: ['toast' => false]));
        $resolver = new RecipientChannelResolver(new NotificationRegistry(['test.toast' => ToastTestNotification::class]), $store, new NotificationChannelResolver());

        $resolved = $resolver->resolve(7, 'test.toast');

        self::assertSame([NotificationChannel::InApp], $resolved->channels);
    }
}
