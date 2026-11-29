<?php

declare(strict_types=1);

namespace App\Tests\Storage\Functional\Command;

use App\Storage\Application\Contract\StorageLayoutDetectorInterface;
use App\Storage\Application\Event\StorageMeasured;
use App\Storage\Application\Layout\StorageLayout;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Storage\StorageFixtureDirectory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The wired command on a fixture directory and the test database. Options, output and failures are in the unit
 * AnalyzeStorageCommandTest, the measurement in StorageAnalyzerTest and FilesystemStorageScannerTest.
 */
final class AnalyzeStorageCommandTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private StorageFixtureDirectory $fixture;

    #[\Override]
    protected function setUp(): void
    {
        $this->fixture = new StorageFixtureDirectory();
        $this->fixture->file('src/Kernel.php', 100);
        $this->fixture->file('var/imports/a.csv', 5000);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->fixture->remove();
        parent::tearDown();
    }

    public function testADryRunPrintsTheBreakdownAndStoresNothing(): void
    {
        $tester = $this->tester();

        $status = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $status);
        $display = $tester->getDisplay();
        self::assertStringContainsString('Storage analysis', $display);
        self::assertStringContainsString($this->fixture->path, $display);
        self::assertStringContainsString('By category', $display);
        self::assertStringContainsString('Dry run: nothing was stored.', $display);
        self::assertSame(0, $this->rowCount());
    }

    public function testPersistStoresTheDayAndAnnouncesIt(): void
    {
        self::mockTime('2026-11-29 10:00:00');
        $tester = $this->tester();
        $announced = $this->announcedDays();

        $tester->execute(['--persist' => true, '--format' => 'json']);

        $payload = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(['measured_on' => '2026-11-29', 'replaced_earlier_run' => false, 'announced' => true], $payload['stored']);
        self::assertSame(1, $this->rowCount());
        self::assertSame(['2026-11-29'], $announced->days);
    }

    private function rowCount(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM storage_measurement');
    }

    /**
     * Collects the day of every StorageMeasured event in the returned object.
     */
    private function announcedDays(): \stdClass
    {
        $announced = new \stdClass();
        $announced->days = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(StorageMeasured::class, static function (StorageMeasured $event) use ($announced): void {
            $announced->days[] = $event->measuredOn->format('Y-m-d');
        });

        return $announced;
    }

    private function tester(): CommandTester
    {
        $kernel = self::bootKernel();
        self::getContainer()->set(StorageLayoutDetectorInterface::class, new readonly class($this->fixture->path) implements StorageLayoutDetectorInterface {
            public function __construct(private string $root)
            {
            }

            #[\Override]
            public function detect(): StorageLayout
            {
                return StorageLayout::standalone($this->root);
            }
        });

        return new CommandTester(new Application($kernel)->find('app:storage:analyze'));
    }
}
