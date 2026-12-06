<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\EventSubscriber;

use App\Tests\Support\Storage\RecordingNotificationPublisher;
use App\User\Application\Event\UserBecameParticipant;
use App\User\Infrastructure\EventSubscriber\ParticipationActivatedNotificationSubscriber;
use PHPUnit\Framework\TestCase;

/**
 * #1819: every activation notifies, so the deduplication key comes from the activation, not from the time. The
 * subscriber reads no clock, so the activations below happen "in the same second". The spy keeps one notification
 * per deduplication key, like the real publisher.
 */
final class ParticipationActivatedNotificationSubscriberTest extends TestCase
{
    public function testTwoActivationsInTheSameSecondAreTwoNotifications(): void
    {
        $publisher = new RecordingNotificationPublisher();
        $subscriber = new ParticipationActivatedNotificationSubscriber($publisher);

        $subscriber->onUserBecameParticipant(new UserBecameParticipant(7));
        $subscriber->onUserBecameParticipant(new UserBecameParticipant(7));

        self::assertCount(2, $publisher->published);
    }

    public function testTheSameActivationHandledTwiceIsOneNotification(): void
    {
        $publisher = new RecordingNotificationPublisher();
        $subscriber = new ParticipationActivatedNotificationSubscriber($publisher);
        $event = new UserBecameParticipant(7);

        $subscriber->onUserBecameParticipant($event);
        $subscriber->onUserBecameParticipant($event);

        self::assertSame(['participation.activated:7:'.$event->activationId], array_keys($publisher->published));
    }
}
