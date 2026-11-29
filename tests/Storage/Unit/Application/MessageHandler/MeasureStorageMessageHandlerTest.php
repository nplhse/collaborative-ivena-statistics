<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\MessageHandler;

use App\Shared\Application\JobRun\CurrentJobRunInterface;
use App\Storage\Application\Measurement\StorageMeasurementRecorder;
use App\Storage\Application\Message\MeasureStorageMessage;
use App\Storage\Application\MessageHandler\MeasureStorageMessageHandler;
use App\Tests\Support\Storage\InMemoryStorageMeasurementRepository;
use App\Tests\Support\Storage\StubStorageAnalyzer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class MeasureStorageMessageHandlerTest extends TestCase
{
    private InMemoryStorageMeasurementRepository $repository;

    private LockFactory $lockFactory;

    /** @var array<string, int|bool|string|null> */
    private array $metrics = [];

    private ?string $skipped = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->repository = new InMemoryStorageMeasurementRepository();
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function testStoresTheMeasurementOfTheDay(): void
    {
        $handler = $this->handler();

        $handler(new MeasureStorageMessage());

        self::assertNotNull($this->repository->findForDay(new \DateTimeImmutable(StubStorageAnalyzer::MEASURED_ON)));
        self::assertNull($this->skipped);
    }

    /**
     * @return iterable<string, array{bool, array<string, int|string>}>
     */
    public static function runs(): iterable
    {
        yield 'complete' => [false, ['level' => 'notice', 'failures' => 0]];
        yield 'database not readable' => [true, ['level' => 'unknown', 'failures' => 1]];
    }

    /**
     * @param array<string, int|string> $expected
     */
    #[DataProvider('runs')]
    public function testAddsTheLevelAndTheFailuresToTheJobRun(bool $databaseFails, array $expected): void
    {
        $handler = $this->handler($databaseFails);

        $handler(new MeasureStorageMessage());

        self::assertSame($expected, $this->metrics);
    }

    public function testSkipsTheRunWhileAnotherMeasurementRuns(): void
    {
        $lock = $this->lockFactory->createLock('storage-measurement');
        $lock->acquire();
        $logger = new BufferingLogger();
        $handler = $this->handler(logger: $logger);

        $handler(new MeasureStorageMessage());

        self::assertSame('already_running', $this->skipped);
        self::assertSame([], $this->metrics);
        self::assertNull($this->repository->latest());
        self::assertSame('Scheduled storage measurement skipped: another measurement is in progress.', $logger->cleanLogs()[0][1]);
    }

    private function handler(bool $databaseFails = false, LoggerInterface $logger = new NullLogger()): MeasureStorageMessageHandler
    {
        $recorder = new StorageMeasurementRecorder(
            StubStorageAnalyzer::create(databaseFails: $databaseFails),
            $this->repository,
            new EventDispatcher(),
            $this->lockFactory,
        );

        $jobRun = $this->createStub(CurrentJobRunInterface::class);
        $jobRun->method('addMetrics')->willReturnCallback(function (array $metrics): void {
            $this->metrics = [...$this->metrics, ...$metrics];
        });
        $jobRun->method('markSkipped')->willReturnCallback(function (string $reason): void {
            $this->skipped = $reason;
        });

        return new MeasureStorageMessageHandler($recorder, $logger, $jobRun);
    }
}
