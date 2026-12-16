<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Monitoring;

use App\Import\Application\Contracts\ImportRunTelemetryInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\DTO\ImportRunContext;
use App\Import\Application\DTO\ImportSummary;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use App\Import\Infrastructure\EventSubscriber\ImportRunRetriesExhaustedSubscriber;
use App\Import\Infrastructure\Monitoring\ImportRunTelemetry;
use App\Import\Infrastructure\Monitoring\TimedRejectWriter;
use App\Import\Infrastructure\Monitoring\TimedRowReader;
use App\Shared\Application\DateTime\DurationClockInterface;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunRecorder;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholdConfig;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Tests\Import\Doubles\InMemoryRejectWriter;
use App\Tests\Import\Doubles\InMemoryRowReader;
use App\Tests\Import\Integration\Application\MessageHandler\ImportAllocationsMessageHandlerTestCase;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Sentry\State\HubInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class ImportRunTelemetryTest extends ImportAllocationsMessageHandlerTestCase
{
    use ClockSensitiveTrait;

    private BufferingLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->logger = new BufferingLogger();
    }

    #[\Override]
    protected function tearDown(): void
    {
        // A BufferingLogger prints the logs nobody read when it is destroyed.
        $this->logger->cleanLogs();
        parent::tearDown();
    }

    public function testARetriedRunGetsTheNextAttemptAndTheAttemptsThreshold(): void
    {
        [$telemetry, $logger] = $this->telemetry();
        [$context, $import] = $this->startedRun();

        $telemetry->begin($context, $import);
        $telemetry->end(ImportRunTelemetryInterface::STATUS_RETRYING, new \RuntimeException('deadlock on hospital Klinikum'));
        $telemetry->begin($context, $import);
        $telemetry->end('completed');

        $rows = $this->connection()->fetchAllAssociative(
            'SELECT status, attempt, thresholds_exceeded, error_class FROM job_run WHERE import_run_id = ? ORDER BY attempt',
            [$context->runId->toRfc4122()],
        );
        self::assertSame([
            ['status' => 'retrying', 'attempt' => 1, 'thresholds_exceeded' => null, 'error_class' => \RuntimeException::class],
            ['status' => 'completed', 'attempt' => 2, 'thresholds_exceeded' => 'attempts', 'error_class' => null],
        ], $rows);

        $logs = $logger->cleanLogs();
        $summaries = $this->contextsOf($logs, 'import.run.summary');
        self::assertCount(2, $summaries);
        self::assertSame('retrying', $summaries[0]['status']);
        self::assertSame(\RuntimeException::class, $summaries[0]['error_class']);
        self::assertSame('allocation_import', $summaries[1]['job']);
        self::assertSame('console', $summaries[1]['trigger']);
        self::assertSame($context->importId, $summaries[1]['import_id']);
        self::assertArrayNotHasKey('msg', $summaries[0], 'Error messages stay local.');
        self::assertCount(1, $this->contextsOf($logs, 'import.run.threshold_exceeded'));
    }

    public function testTheLastRetryingAttemptFailsWhenMessengerGivesUp(): void
    {
        [$telemetry] = $this->telemetry();
        [$context, $import] = $this->startedRun();
        $message = new ImportAllocationsMessage($context->importId, $context->runId->toRfc4122());
        $telemetry->begin($context, $import);
        $telemetry->end(ImportRunTelemetryInterface::STATUS_RETRYING, new \RuntimeException('deadlock'));

        self::getContainer()->get(ImportRunRetriesExhaustedSubscriber::class)
            ->onMessageFailed(new WorkerMessageFailedEvent(new Envelope($message), 'async_priority_high', new \RuntimeException('deadlock')));

        self::assertSame('failed', $this->connection()->fetchOne('SELECT status FROM import_run WHERE id = ?', [$context->runId->toRfc4122()]));
        self::assertSame(
            [['status' => 'failed', 'attempt' => 1, 'error_class' => \RuntimeException::class]],
            $this->connection()->fetchAllAssociative('SELECT status, attempt, error_class FROM job_run WHERE import_run_id = ?', [$context->runId->toRfc4122()]),
        );

        // A second notification for the same run changes nothing.
        [$again, $logger] = $this->telemetry();
        $again->retriesExhausted($context->importId, $context->runId->toRfc4122(), ImportType::ALLOCATION);
        self::assertSame([], $this->contextsOf($logger->cleanLogs(), 'import.run.retries_exhausted'));
    }

    public function testRetriesExhaustedLogsTheFailedAttempt(): void
    {
        [$telemetry, $logger] = $this->telemetry();
        [$context, $import] = $this->startedRun();
        $telemetry->begin($context, $import);
        $telemetry->end(ImportRunTelemetryInterface::STATUS_RETRYING);
        $telemetry->begin($context, $import);
        $telemetry->end(ImportRunTelemetryInterface::STATUS_RETRYING);
        $logger->cleanLogs();

        $telemetry->retriesExhausted($context->importId, $context->runId->toRfc4122(), ImportType::ALLOCATION);

        $logs = $this->contextsOf($logger->cleanLogs(), 'import.run.retries_exhausted');
        self::assertCount(1, $logs);
        self::assertSame(2, $logs[0]['attempt']);
        self::assertSame('allocation_import', $logs[0]['job']);
        self::assertSame($context->importId, $logs[0]['import_id']);
        self::assertSame(
            ['retrying', 'failed'],
            $this->connection()->fetchFirstColumn('SELECT status FROM job_run WHERE import_run_id = ? ORDER BY attempt', [$context->runId->toRfc4122()]),
            'Only the last attempt fails; the earlier one was retried.',
        );
    }

    public function testARunningAttemptOfADeadWorkerIsAbandoned(): void
    {
        [$telemetry] = $this->telemetry();
        [$context, $import] = $this->startedRun();

        $telemetry->begin($context, $import);
        // The worker dies: no end(). Messenger redelivers the message.
        [$retry] = $this->telemetry();
        $retry->begin($context, $import);
        $retry->end('completed');

        self::assertSame(
            ['abandoned', 'completed'],
            $this->connection()->fetchFirstColumn('SELECT status FROM job_run WHERE import_run_id = ? ORDER BY attempt', [$context->runId->toRfc4122()]),
        );
    }

    public function testThePhasesOfTheRowLoopAreRecorded(): void
    {
        [$telemetry] = $this->telemetry();
        [$context, $import] = $this->startedRun();
        $telemetry->begin($context, $import);

        $reader = $telemetry->timedReader(InMemoryRowReader::fromAssocRows([['a' => '1'], ['a' => '2']]));
        $writer = $telemetry->timedRejectWriter(new InMemoryRejectWriter());
        self::assertInstanceOf(TimedRowReader::class, $reader);
        self::assertInstanceOf(TimedRejectWriter::class, $writer);

        $telemetry->startRows();
        self::assertSame([['a' => '1'], ['a' => '2']], iterator_to_array($reader->rowsAssoc(), false));
        $telemetry->addPersistTime(3_000_000, true);
        $telemetry->addPersistTime(2_000_000, false);
        $telemetry->rowsImported(new ImportSummary(2, 2, 0));
        $telemetry->end('completed');

        $metrics = json_decode((string) $this->connection()->fetchOne('SELECT metrics FROM job_run WHERE import_run_id = ?', [$context->runId->toRfc4122()]), true);
        self::assertIsArray($metrics);
        self::assertSame(1, $metrics['chunks']);
        self::assertSame(5, $metrics['persist_ms']);
        self::assertIsInt($metrics['read_ms']);
        self::assertIsInt($metrics['map_ms']);
    }

    public function testRowsOfOtherHospitalsAndUnknownShortNamesAreCountedAsRowResults(): void
    {
        $sent = [];
        $metrics = new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new NullLogger(),
            static function (string $type, string $name, int|float $value, array $attributes) use (&$sent): void {
                if (MetricCatalog::IMPORT_ROWS === $name) {
                    $sent[$attributes['result']] = $value;
                }
            },
        );
        [$telemetry] = $this->telemetry($metrics);
        [$context, $import] = $this->startedRun();
        $telemetry->begin($context, $import);

        $telemetry->startRows();
        $telemetry->rowsImported(new ImportSummary(2, 2, 0, shortNameReport: new ImportShortNameReport([2 => 240, 3 => 10], ['Praxis Ost' => 2])));
        $telemetry->end('completed');

        self::assertSame(250, $sent['other_hospital'] ?? null);
        self::assertSame(2, $sent['unknown_short_name'] ?? null);
    }

    /**
     * The phases follow the duration clock (#1755): reading the header takes 4 ms of mocked time, which counts as read
     * time; the rows loop takes no time apart from it, so nothing is left for mapping.
     */
    public function testReadingTheHeaderCountsAsReadTime(): void
    {
        [$telemetry] = $this->telemetry();
        [$context, $import] = $this->startedRun();
        self::mockTime('2026-12-07 10:00:00');
        $telemetry->begin($context, $import);
        $reader = $telemetry->timedReader(new readonly class(InMemoryRowReader::fromAssocRows([['a' => '1']])) implements RowReaderInterface {
            public function __construct(private RowReaderInterface $inner)
            {
            }

            #[\Override]
            public function rows(): iterable
            {
                return $this->inner->rows();
            }

            #[\Override]
            public function header(): ?array
            {
                Clock::get()->sleep(0.004);

                return $this->inner->header();
            }

            #[\Override]
            public function rowsAssoc(): iterable
            {
                return $this->inner->rowsAssoc();
            }
        });
        $telemetry->startRows();
        $reader->header();
        $telemetry->addPersistTime(1_000_000, true);
        $telemetry->rowsImported(new ImportSummary(1, 1, 0));

        $telemetry->end('completed');

        $metrics = json_decode((string) $this->connection()->fetchOne('SELECT metrics FROM job_run WHERE import_run_id = ?', [$context->runId->toRfc4122()]), true);
        self::assertIsArray($metrics);
        self::assertSame([4, 0, 1], [$metrics['read_ms'], $metrics['map_ms'], $metrics['persist_ms']]);
    }

    public function testWithoutABegunRunNothingIsRecordedOrWrapped(): void
    {
        [$telemetry, $logger] = $this->telemetry();
        $reader = InMemoryRowReader::fromAssocRows([]);

        self::assertSame($reader, $telemetry->timedReader($reader));
        $telemetry->startRows();
        $telemetry->addPersistTime(1_000, true);
        $telemetry->end('completed');

        self::assertSame(0, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM job_run WHERE job IN ('allocation_import', 'closure_import')"));
        self::assertSame([], $this->contextsOf($logger->cleanLogs(), 'import.run.summary'));
    }

    /**
     * A telemetry of its own, as on a separate worker; all of them log into $this->logger.
     *
     * @return array{ImportRunTelemetry, BufferingLogger}
     */
    private function telemetry(?OperationalMetrics $metrics = null): array
    {
        $container = self::getContainer();

        return [new ImportRunTelemetry(
            $container->get(JobRunRecorder::class),
            // No duration or memory limits: the test process memory (coverage, ParaTest) must not decide the result.
            new JobRunThresholdConfig([]),
            $container->get(HubInterface::class),
            $this->connection(),
            $this->logger,
            $container->get(DurationClockInterface::class),
            $metrics,
        ), $this->logger];
    }

    /**
     * @return array{ImportRunContext, Import}
     */
    private function startedRun(): array
    {
        ['id' => $id] = $this->arrangeSingleRowSuccessfulCsvImport();
        $lifecycle = self::getContainer()->get(ImportRunLifecycle::class);
        $run = $lifecycle->register($id, ImportRunTrigger::Console);
        $context = $lifecycle->start(new ImportAllocationsMessage($id, $run->getId()->toRfc4122()));
        self::assertInstanceOf(ImportRunContext::class, $context);
        $import = $this->imports->find($id);
        self::assertInstanceOf(Import::class, $import);

        return [$context, $import];
    }

    /**
     * @param array<array{mixed, string, array<array-key, mixed>}> $logs
     *
     * @return list<array<array-key, mixed>>
     */
    private function contextsOf(array $logs, string $message): array
    {
        return array_values(array_map(
            static fn (array $log): array => $log[2],
            array_filter($logs, static fn (array $log): bool => $log[1] === $message),
        ));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
