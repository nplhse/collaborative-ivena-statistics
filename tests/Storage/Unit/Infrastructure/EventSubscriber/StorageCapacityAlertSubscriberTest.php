<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Infrastructure\EventSubscriber;

use App\Notification\Application\Publishing\NotificationRequest;
use App\Storage\Application\Event\StorageMeasured;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use App\Storage\Infrastructure\EventSubscriber\StorageCapacityAlertSubscriber;
use App\Storage\Infrastructure\Notification\DiskUsagePage;
use App\Storage\Infrastructure\Notification\StorageCapacityAlertNotification;
use App\Tests\Support\Storage\FixedAdminRecipients;
use App\Tests\Support\Storage\InMemoryStorageCapacityAlertStore;
use App\Tests\Support\Storage\InMemoryStorageMeasurementRepository;
use App\Tests\Support\Storage\RecordingNotificationPublisher;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

final class StorageCapacityAlertSubscriberTest extends TestCase
{
    /** Used bytes of a 1000-byte budget that land on each level. */
    private const array USED = [
        'normal' => 500,
        'notice' => 850,
        'warning' => 950,
        'critical' => 995,
        'exceeded' => 1200,
    ];

    private InMemoryStorageCapacityAlertStore $store;
    private InMemoryStorageMeasurementRepository $repository;
    private RecordingNotificationPublisher $publisher;

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new InMemoryStorageCapacityAlertStore();
        $this->repository = new InMemoryStorageMeasurementRepository();
        $this->publisher = new RecordingNotificationPublisher();
    }

    public function testAnEscalationAlertsTheAdministrators(): void
    {
        $this->store->level = CapacityLevel::Notice;

        $this->measure('2026-10-25', CapacityLevel::Critical);

        self::assertCount(1, $this->publisher->requests);
        $request = $this->publisher->requests[0];
        self::assertSame(StorageCapacityAlertNotification::TYPE, $request->type);
        self::assertSame([7, 9], $request->recipientUserIds);
        self::assertSame('storage.capacity_alert:notice-critical:2026-10-25', $request->deduplicationKey);
        self::assertSame('notice', $request->parameters['from']);
        self::assertSame('critical', $request->parameters['to']);
        self::assertSame('budget', $request->parameters['capacitySource']);
        self::assertSame(DiskUsagePage::ROUTE, $request->action?->route);
        self::assertSame(['reference' => 'storage_measurement:1'], $request->metadata);
    }

    public function testRemembersTheNotifiedLevel(): void
    {
        $this->store->level = CapacityLevel::Notice;

        $this->measure('2026-10-25', CapacityLevel::Critical);

        self::assertSame([[CapacityLevel::Critical, '2026-10-25', '2026-10-25T03:31:00+00:00']], $this->store->recorded);
    }

    /**
     * @return iterable<string, array{CapacityLevel, CapacityLevel, string, string}>
     */
    public static function changes(): iterable
    {
        yield 'escalation' => [CapacityLevel::Notice, CapacityLevel::Critical, 'escalated', 'storage.capacity_alert:notice-critical:2026-10-25'];
        yield 'de-escalation' => [CapacityLevel::Critical, CapacityLevel::Warning, 'deescalated', 'storage.capacity_alert:critical-warning:2026-10-25'];
        yield 'resolution' => [CapacityLevel::Critical, CapacityLevel::Normal, 'resolved', 'storage.capacity_alert:critical-normal:2026-10-25'];
    }

    #[DataProvider('changes')]
    public function testAlertsEveryChangeInItsDirection(CapacityLevel $from, CapacityLevel $to, string $direction, string $key): void
    {
        $this->store->level = $from;

        $this->measure('2026-10-25', $to);

        self::assertCount(1, $this->publisher->requests);
        self::assertSame($direction, $this->publisher->requests[0]->parameters['direction']);
        self::assertSame($key, $this->publisher->requests[0]->deduplicationKey);
        self::assertSame($to, $this->store->level);
    }

    public function testAnUnchangedLevelSendsNothingOnALaterDay(): void
    {
        $this->store->level = CapacityLevel::Warning;

        $this->measure('2026-10-24', CapacityLevel::Warning);

        self::assertSame([], $this->publisher->requests);
        self::assertSame([], $this->store->recorded);
    }

    public function testNormalWithoutEarlierAlertSendsNothing(): void
    {
        $this->measure('2026-10-25', CapacityLevel::Normal);

        self::assertSame([], $this->publisher->requests);
        self::assertSame([], $this->store->recorded);
    }

    public function testARiseAfterAFallAlertsAgain(): void
    {
        $this->measure('2026-10-20', CapacityLevel::Warning);
        $this->measure('2026-10-21', CapacityLevel::Notice);
        $this->measure('2026-10-22', CapacityLevel::Warning);
        $this->measure('2026-10-23', CapacityLevel::Normal);
        $this->measure('2026-10-24', CapacityLevel::Notice);

        self::assertSame([
            'storage.capacity_alert:normal-warning:2026-10-20',
            'storage.capacity_alert:warning-notice:2026-10-21',
            'storage.capacity_alert:notice-warning:2026-10-22',
            'storage.capacity_alert:warning-normal:2026-10-23',
            'storage.capacity_alert:normal-notice:2026-10-24',
        ], array_map(static fn (NotificationRequest $request): string => $request->deduplicationKey, $this->publisher->requests));
    }

    public function testARerunOnTheSameDayIsNoChange(): void
    {
        $this->measure('2026-10-25', CapacityLevel::Critical);

        $this->measure('2026-10-25', CapacityLevel::Critical);

        self::assertCount(1, $this->publisher->requests, 'the level was recorded, so the rerun is no change');
    }

    public function testARerunWhoseLevelWasNotRecordedReusesTheKey(): void
    {
        $this->measure('2026-10-25', CapacityLevel::Critical);
        $this->store->level = CapacityLevel::Normal;

        $this->measure('2026-10-25', CapacityLevel::Critical);

        self::assertCount(2, $this->publisher->requests);
        self::assertSame($this->publisher->requests[0]->deduplicationKey, $this->publisher->requests[1]->deduplicationKey);
        self::assertCount(1, $this->publisher->published, 'the publisher drops the second request');
    }

    public function testAnUnknownLevelSendsNothingAndChangesNothing(): void
    {
        $this->store->level = CapacityLevel::Warning;

        $this->measure('2026-10-25', CapacityLevel::Unknown);

        self::assertSame([], $this->publisher->requests);
        self::assertSame([], $this->store->recorded);
        self::assertSame(CapacityLevel::Warning, $this->store->lastNotifiedLevel());
    }

    public function testWithoutAdministratorsNothingIsSentOrRemembered(): void
    {
        $subscriber = $this->subscriber(new FixedAdminRecipients([]));

        $this->measure('2026-10-25', CapacityLevel::Critical, $subscriber);

        self::assertSame([], $this->publisher->requests);
        self::assertSame([], $this->store->recorded, 'the next administrator still learns about the level');
    }

    public function testAMissingMeasurementSendsNothing(): void
    {
        $subscriber = $this->subscriber();

        $subscriber->onStorageMeasured(new StorageMeasured(41, new \DateTimeImmutable('2026-10-25'), CapacityLevel::Critical));

        self::assertSame([], $this->publisher->requests);
        self::assertSame(CapacityLevel::Normal, $this->store->level);
    }

    public function testAnEventForAnotherMeasurementOfTheDaySendsNothing(): void
    {
        $this->repository->save(StorageMeasurementBuilder::create(usedBytes: 995, level: CapacityLevel::Critical, id: 42));
        $subscriber = $this->subscriber();

        $subscriber->onStorageMeasured(new StorageMeasured(41, new \DateTimeImmutable('2026-10-25'), CapacityLevel::Critical));

        self::assertSame([], $this->publisher->requests);
        self::assertSame(CapacityLevel::Normal, $this->store->level);
    }

    /**
     * Stores the measurement and announces the stored one, as StorageMeasurementRecorder does: a rerun on the same
     * day announces the measurement stored first, with its id and the new level.
     */
    private function measure(string $day, CapacityLevel $level, ?StorageCapacityAlertSubscriber $subscriber = null): void
    {
        $stored = $this->repository->save(StorageMeasurementBuilder::create(
            day: $day,
            usedBytes: self::USED[$level->value] ?? null,
            level: $level,
            source: CapacitySource::Budget,
        ));

        ($subscriber ?? $this->subscriber())->onStorageMeasured(new StorageMeasured((int) $stored->getId(), $stored->getMeasuredOn(), $stored->getLevel()));
    }

    private function subscriber(?FixedAdminRecipients $recipients = null): StorageCapacityAlertSubscriber
    {
        return new StorageCapacityAlertSubscriber(
            $this->store,
            $this->repository,
            $recipients ?? new FixedAdminRecipients(),
            $this->publisher,
            new MockClock(new \DateTimeImmutable('2026-10-25 03:31:00', new \DateTimeZone('UTC'))),
        );
    }
}
