<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Application\MessageHandler;

use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Event\StorageMeasured;
use App\Storage\Application\Layout\StorageLayout;
use App\Storage\Application\Message\MeasureStorageMessage;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The scheduled message through the bus, the handler and the recorder into the database. The branches of handler
 * and recorder are unit tests (MeasureStorageMessageHandlerTest, StorageMeasurementRecorderTest).
 */
final class ScheduledStorageMeasurementTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private StorageFixtureDirectory $fixture;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->fixture->file('var/imports/a.csv', 5000);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    public function testTheScheduledMessageStoresTheDayAndAnnouncesIt(): void
    {
        self::mockTime('2026-11-29 10:00:00');
        self::bootKernel();
        $container = self::getContainer();
        $container->set(StorageLayoutDetectorInterface::class, new readonly class($this->fixture->path) implements StorageLayoutDetectorInterface {
            public function __construct(private string $root)
            {
            }

            #[\Override]
            public function detect(): StorageLayout
            {
                return StorageLayout::standalone($this->root);
            }
        });
        $announced = [];
        $container->get(EventDispatcherInterface::class)->addListener(StorageMeasured::class, static function (StorageMeasured $event) use (&$announced): void {
            $announced[] = $event->measuredOn->format('Y-m-d');
        });

        $container->get(MessageBusInterface::class)->dispatch(new MeasureStorageMessage());

        self::assertSame(['2026-11-29'], $container->get(Connection::class)->fetchFirstColumn('SELECT measured_on FROM storage_measurement'));
        self::assertSame(['2026-11-29'], $announced);
    }
}
