<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Monitoring\Messenger;

use App\Shared\Infrastructure\Monitoring\Messenger\MessengerDispatchMetricSubscriber;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\SendMessageToTransportsEvent;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

final class MessengerDispatchMetricSubscriberTest extends TestCase
{
    /** @var list<array{string, array<string, string>}> */
    private array $sent = [];

    public function testCountsAMessagePerTransportItIsSentTo(): void
    {
        $this->subscriber()->onSend(new SendMessageToTransportsEvent(new Envelope(new \stdClass()), [
            'async_priority_low' => $this->createStub(SenderInterface::class),
            'async_mail' => $this->createStub(SenderInterface::class),
        ]));

        self::assertSame([
            ['messenger.dispatched', ['transport' => 'async_priority_low']],
            ['messenger.dispatched', ['transport' => 'async_mail']],
        ], $this->sent);
    }

    public function testDoesNotCountARetryAgain(): void
    {
        $this->subscriber()->onSend(new SendMessageToTransportsEvent(
            new Envelope(new \stdClass(), [new RedeliveryStamp(1)]),
            ['async_priority_low' => $this->createStub(SenderInterface::class)],
        ));

        self::assertSame([], $this->sent);
    }

    private function subscriber(): MessengerDispatchMetricSubscriber
    {
        return new MessengerDispatchMetricSubscriber(new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new NullLogger(),
            function (string $type, string $name, int|float $value, array $attributes): void {
                $this->sent[] = [$name, $attributes];
            },
        ));
    }
}
