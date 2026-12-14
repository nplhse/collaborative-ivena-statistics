<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\EventSubscriber;

use App\Storage\Application\Contract\StorageCapacityAlertStoreInterface;
use App\Storage\Application\Contract\StorageMeasurementRepositoryInterface;
use App\Storage\Application\Event\StorageMeasured;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationPreferenceTestState;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Storage alert and daily report through the real notification system (ADR 016, ADR 017): only the wiring.
 * Which change alerts and when is in the unit tests of the subscribers, the texts in StorageNotificationParametersTest
 * and StorageEmailCustomizerTest.
 */
final class StorageNotificationsTest extends DatabaseKernelTestCase
{
    private const int MB = 1024 * 1024;

    private Connection $connection;
    private StorageMeasurementRepositoryInterface $measurements;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->measurements = self::getContainer()->get(StorageMeasurementRepositoryInterface::class);
    }

    public function testAnEscalationRecordsTheAlertAndNotifiesAdministratorsInAppAndByEmail(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['email' => 'admin-storage@example.test']);
        $user = UserFactory::createOne();
        $measurement = $this->save(StorageMeasurementBuilder::create(usedBytes: 995 * self::MB, level: CapacityLevel::Critical, capacityBytes: 1000 * self::MB));

        $this->announce($measurement);

        self::assertSame(CapacityLevel::Critical, self::getContainer()->get(StorageCapacityAlertStoreInterface::class)->lastNotifiedLevel());
        self::assertSame(['storage.capacity_alert'], $this->types($admin), 'the daily report is opt-in');
        self::assertSame([], $this->types($user));
        self::assertSame(
            ['priority' => 'high', 'access_scope' => 'role', 'required_role' => 'ROLE_ADMIN', 'action_route' => 'app_admin_dashboard_operations_storage'],
            $this->connection->fetchAssociative('SELECT priority, access_scope, required_role, action_route FROM notification WHERE recipient_id = ?', [$admin->getId()]),
        );
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage() ?? self::fail('No email.'), 'To', 'admin-storage@example.test');
    }

    public function testTheDailyReportGoesOnlyToAdministratorsWhoOptedIn(): void
    {
        $subscribed = UserFactory::new()->asAdmin()->create(['email' => 'report@example.test']);
        $other = UserFactory::new()->asAdmin()->create();
        $preferences = new NotificationPreferenceTestState($this->connection);
        $preferences->switchOn($subscribed, 'storage.daily_report', 'in_app');
        $preferences->switchOn($subscribed, 'storage.daily_report', 'email');
        $measurement = $this->save(StorageMeasurementBuilder::create(usedBytes: 450 * self::MB, level: CapacityLevel::Normal, capacityBytes: 1000 * self::MB));

        $this->announce($measurement);

        self::assertSame(['storage.daily_report'], $this->types($subscribed));
        self::assertSame([], $this->types($other));
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage() ?? self::fail('No email.'), 'To', 'report@example.test');
    }

    private function save(StorageMeasurement $measurement): StorageMeasurement
    {
        return $this->measurements->save($measurement);
    }

    private function announce(?StorageMeasurement $measurement): void
    {
        self::assertInstanceOf(StorageMeasurement::class, $measurement);
        self::getContainer()->get(EventDispatcherInterface::class)->dispatch(
            new StorageMeasured((int) $measurement->getId(), $measurement->getMeasuredOn(), $measurement->getLevel()),
        );
    }

    /**
     * @return list<string>
     */
    private function types(User $user): array
    {
        return array_map(strval(...), $this->connection->fetchFirstColumn('SELECT type FROM notification WHERE recipient_id = ? ORDER BY type', [$user->getId()]));
    }
}
