<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Messenger;

use App\Shared\Infrastructure\Monitoring\Messenger\MessengerCorrelationContext;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\State\Hub;
use Sentry\State\Scope;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

final class MessengerCorrelationContextTest extends TestCase
{
    public function testTheIdOfTheHandledMessageGoesIntoLogsAndTheSentryScope(): void
    {
        $hub = new Hub(ClientBuilder::create()->getClient());
        $context = new MessengerCorrelationContext($hub);

        $context->onReceived($this->received(new CorrelationStamp('import-batch-12')));

        self::assertSame(['correlation_id' => 'import-batch-12'], $context($this->record())->extra);
        self::assertSame(['messenger.correlation_id' => 'import-batch-12'], $this->tags($hub));
    }

    public function testTheIdIsForgottenWhenTheMessageIsFinished(): void
    {
        $hub = new Hub(ClientBuilder::create()->getClient());
        $context = new MessengerCorrelationContext($hub);
        $context->onReceived($this->received(new CorrelationStamp('import-batch-12')));

        $context->onFinished();

        self::assertSame([], $context($this->record())->extra);
        self::assertSame([], $this->tags($hub));
    }

    public function testLogsOutsideAWorkerMessageStayUnchanged(): void
    {
        $context = new MessengerCorrelationContext(new Hub(ClientBuilder::create()->getClient()));

        $record = $context($this->record());

        self::assertSame([], $record->extra);
    }

    public function testAMessageWithoutCorrelationIdDoesNotKeepThePreviousOne(): void
    {
        $hub = new Hub(ClientBuilder::create()->getClient());
        $context = new MessengerCorrelationContext($hub);
        // A listener may stop the handling after "received"; then neither "handled" nor "failed" follows.
        $context->onReceived($this->received(new CorrelationStamp('import-batch-12')));

        $context->onReceived($this->received());

        self::assertSame([], $context($this->record())->extra);
        self::assertSame([], $this->tags($hub));
    }

    private function received(CorrelationStamp ...$stamps): WorkerMessageReceivedEvent
    {
        return new WorkerMessageReceivedEvent(new Envelope(new \stdClass(), $stamps), 'async_priority_low');
    }

    private function record(): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable('2026-12-17 10:00:00'), 'import', Level::Info, 'import.run.summary');
    }

    /**
     * @return array<string, string>
     */
    private function tags(Hub $hub): array
    {
        $event = Event::createEvent();
        $hub->configureScope(static function (Scope $scope) use (&$event): void {
            $event = $scope->applyToEvent($event) ?? $event;
        });

        return $event->getTags();
    }
}
