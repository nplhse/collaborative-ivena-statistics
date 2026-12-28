<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Monitoring;

use App\Shared\Infrastructure\Monitoring\JobRun\CurrentJobRun;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunMiddleware;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunRecorder;
use App\Shared\Infrastructure\Monitoring\JobRun\JobRunThresholdConfig;
use App\Shared\Infrastructure\Monitoring\JobRun\RecordedJobsInterface;
use App\Shared\Infrastructure\Monitoring\Messenger\MessengerMetricRecorder;
use App\Shared\Infrastructure\Monitoring\Messenger\MessengerMetricSubscriber;
use App\Storage\Application\Message\MeasureStorageMessage;
use App\Tests\Support\DateTime\ClockDurationClock;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class MessengerMetricSubscriberTest extends KernelTestCase
{
    private const string TRANSPORT = 'async_priority_low';
    private const int MB = 1024 * 1024;

    public function testAHandledMessageIsCountedWithItsDurationAndRetryState(): void
    {
        $clock = new MockClock('2026-10-26 08:15:00', 'UTC');
        $subscriber = $this->subscriber($clock);

        $first = new Envelope(new MeasureStorageMessage());
        $subscriber->onReceived(new WorkerMessageReceivedEvent($first, self::TRANSPORT));
        $clock->sleep(0.25);
        $subscriber->onHandled(new WorkerMessageHandledEvent($first, self::TRANSPORT));

        $retried = new Envelope(new MeasureStorageMessage(), [new RedeliveryStamp(1)]);
        $subscriber->onReceived(new WorkerMessageReceivedEvent($retried, self::TRANSPORT));
        $clock->sleep(1.5);
        $subscriber->onHandled(new WorkerMessageHandledEvent($retried, self::TRANSPORT));

        self::assertSame(
            ['message_class' => MeasureStorageMessage::class, 'transport' => self::TRANSPORT, 'attempts' => 2, 'handled' => 2, 'handled_after_retry' => 1, 'failed' => 0, 'duration_ms_sum' => 1750, 'duration_ms_max' => 1500],
            $this->metric(),
        );
    }

    public function testThePeakMemoryOfAnAttemptIsMeasuredFromItsReceivedEvent(): void
    {
        $clock = new MockClock('2026-10-26 08:15:00', 'UTC');
        $subscriber = $this->subscriber($clock);
        $envelope = new Envelope(new MeasureStorageMessage());

        $subscriber->onReceived(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $atReceived = memory_get_usage(true);
        $this->allocate(32 * self::MB);
        $subscriber->onHandled(new WorkerMessageHandledEvent($envelope, self::TRANSPORT));
        $clock->sleep(3600);
        $subscriber->onReceived(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $subscriber->onHandled(new WorkerMessageHandledEvent($envelope, self::TRANSPORT));

        $peaks = array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT memory_peak_bytes_max FROM messenger_metric ORDER BY bucket_start'));
        self::assertCount(2, $peaks);
        self::assertGreaterThanOrEqual($atReceived + 32 * self::MB, $peaks[0]);
        self::assertGreaterThan(0, $peaks[1]);
        self::assertLessThan($peaks[0], $peaks[1], 'The second attempt starts with a new peak.');
    }

    /**
     * The worker dispatches WorkerMessageReceivedEvent before the bus runs JobRunMiddleware, which resets the peak
     * again right before the handler: both values include the handler (32 MB), the time between the event and the
     * middleware (64 MB here) is lost for both.
     */
    public function testInAWorkerTheAttemptAndTheJobRunBothKeepTheHandlersPeak(): void
    {
        $clock = new MockClock('2026-10-26 08:15:00', 'UTC');
        $transport = new InMemoryTransport();
        $transport->send(new Envelope(new \stdClass()));
        $dispatcher = new EventDispatcher();
        $subscriber = $this->subscriber($clock);
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, $subscriber->onReceived(...));
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, function (): void {
            $this->allocate(64 * self::MB);
        }, -10);
        $dispatcher->addListener(WorkerMessageHandledEvent::class, $subscriber->onHandled(...));
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(1));
        $bus = new MessageBus([
            $this->jobRunMiddleware($clock),
            new HandleMessageMiddleware(new HandlersLocator([\stdClass::class => [function (): void {
                $this->allocate(32 * self::MB);
            }]])),
        ]);
        $beforeRun = memory_get_usage(true);

        new Worker([self::TRANSPORT => $transport], $bus, $dispatcher, clock: $clock)->run();

        $peaks = [
            'messenger_metric' => (int) $this->connection()->fetchOne('SELECT memory_peak_bytes_max FROM messenger_metric'),
            'job_run' => (int) $this->connection()->fetchOne('SELECT peak_memory_bytes FROM job_run'),
        ];
        foreach ($peaks as $table => $peak) {
            self::assertGreaterThanOrEqual($beforeRun + 32 * self::MB, $peak, $table);
            self::assertLessThan($beforeRun + 64 * self::MB, $peak, $table);
        }
    }

    public function testAnAttemptWithoutAReceivedEventCountsWithoutDuration(): void
    {
        $clock = new MockClock('2026-10-26 08:15:00', 'UTC');
        $subscriber = $this->subscriber($clock);
        $envelope = new Envelope(new MeasureStorageMessage());

        $subscriber->onReceived(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $subscriber->onHandled(new WorkerMessageHandledEvent($envelope, self::TRANSPORT));
        $clock->sleep(2);
        // The start belongs to the attempt above; a second handled event has none.
        $subscriber->onHandled(new WorkerMessageHandledEvent($envelope, self::TRANSPORT));

        $metric = $this->metric();
        self::assertSame(2, $metric['attempts']);
        self::assertSame(0, $metric['duration_ms_sum']);
    }

    public function testAFailureRecordsTheHandlerExceptionAndTheAttemptNumber(): void
    {
        $clock = new MockClock('2026-10-26 08:15:00', 'UTC');
        $subscriber = $this->subscriber($clock);
        $envelope = new Envelope(new MeasureStorageMessage(), [new RedeliveryStamp(2)]);
        $failure = new HandlerFailedException($envelope, [new \DomainException('Klinikum Beispiel')]);

        $subscriber->onReceived(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $clock->sleep(0.1);
        $subscriber->onFailed(new WorkerMessageFailedEvent($envelope, self::TRANSPORT, $failure));

        $row = $this->connection()->fetchAssociative('SELECT attempt, will_retry, error_class FROM messenger_failure');
        self::assertIsArray($row);
        self::assertSame(3, (int) $row['attempt']);
        self::assertFalse((bool) $row['will_retry']);
        self::assertSame(\DomainException::class, $row['error_class']);

        $metric = $this->metric();
        self::assertSame(1, $metric['failed']);
        self::assertSame(100, $metric['duration_ms_sum']);
    }

    public function testTheContainerCountsAFailureAsRetriedWhileMessengerRetriesIt(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        $envelope = new Envelope(new MeasureStorageMessage());

        $dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $dispatcher->dispatch(new WorkerMessageFailedEvent($envelope, self::TRANSPORT, new \RuntimeException('temporary')));

        $metric = $this->metric();
        self::assertSame(1, $metric['attempts']);
        self::assertSame(0, $metric['failed']);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT retried FROM messenger_metric'));
    }

    public function testTheContainerCountsAFailureAsFailedOnceTheRetriesAreUsedUp(): void
    {
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);
        // async_priority_low allows three retries.
        $envelope = new Envelope(new MeasureStorageMessage(), [new RedeliveryStamp(3)]);

        $dispatcher->dispatch(new WorkerMessageReceivedEvent($envelope, self::TRANSPORT));
        $dispatcher->dispatch(new WorkerMessageFailedEvent($envelope, self::TRANSPORT, new \RuntimeException('permanent')));

        $metric = $this->metric();
        self::assertSame(1, $metric['failed']);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT retried FROM messenger_metric'));
        self::assertSame(4, (int) $this->connection()->fetchOne('SELECT attempt FROM messenger_failure'));
    }

    /**
     * @return array{message_class: string, transport: string, attempts: int, handled: int, handled_after_retry: int, failed: int, duration_ms_sum: int, duration_ms_max: int}
     */
    private function metric(): array
    {
        $rows = $this->connection()->fetchAllAssociative('SELECT * FROM messenger_metric');
        self::assertCount(1, $rows);
        $row = $rows[0];

        return [
            'message_class' => (string) $row['message_class'],
            'transport' => (string) $row['transport'],
            'attempts' => (int) $row['attempts'],
            'handled' => (int) $row['handled'],
            'handled_after_retry' => (int) $row['handled_after_retry'],
            'failed' => (int) $row['failed'],
            'duration_ms_sum' => (int) $row['duration_ms_sum'],
            'duration_ms_max' => (int) $row['duration_ms_max'],
        ];
    }

    /**
     * Raises the process peak by at least $bytes and frees the memory again.
     */
    private function allocate(int $bytes): void
    {
        $block = str_repeat('x', $bytes);
        unset($block);
    }

    private function jobRunMiddleware(MockClock $clock): JobRunMiddleware
    {
        $recordedJobs = new class implements RecordedJobsInterface {
            #[\Override]
            public function recordedJobs(): array
            {
                return [\stdClass::class => 'test_job'];
            }
        };

        return new JobRunMiddleware(
            new JobRunRecorder($this->connection(), $clock, new NullLogger()),
            new JobRunThresholdConfig([]),
            new CurrentJobRun(),
            new ClockDurationClock($clock),
            new SendersLocator([], new ServiceLocator([])),
            [$recordedJobs],
        );
    }

    private function subscriber(MockClock $clock): MessengerMetricSubscriber
    {
        return new MessengerMetricSubscriber(new MessengerMetricRecorder($this->connection(), $clock, new NullLogger()), new ClockDurationClock($clock));
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
