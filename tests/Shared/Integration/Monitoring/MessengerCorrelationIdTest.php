<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Monitoring;

use App\Statistics\Application\Message\WarmCaseFlowCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Stamp\CausationStamp;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;

/**
 * `framework.messenger.identity_stamps` (#2701): every message gets an id and a correlation id, and the messages a
 * handler dispatches inherit the correlation id of the message it handles.
 */
final class MessengerCorrelationIdTest extends KernelTestCase
{
    private ?MessageBus $bus = null;

    public function testAQueuedMessageCarriesItsIdAsCorrelationId(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new WarmCaseFlowCache());

        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async_priority_low');
        $envelopes = $transport->getSent();
        self::assertCount(1, $envelopes);
        $messageId = $envelopes[0]->last(MessageIdStamp::class)?->getId();
        self::assertNotNull($messageId);
        self::assertSame($messageId, $envelopes[0]->last(CorrelationStamp::class)?->getId());
    }

    public function testAFollowUpMessageCarriesTheCorrelationIdOfTheMessageAWorkerHandles(): void
    {
        $transport = new InMemoryTransport();
        $bus = $this->bus($transport);
        $cause = new Envelope(new \stdClass(), [
            new ReceivedStamp('async_priority_high'),
            new MessageIdStamp('cause-1'),
            new CorrelationStamp('import-batch-12'),
        ]);

        $bus->dispatch($cause);

        $followUps = $transport->getSent();
        self::assertCount(1, $followUps);
        self::assertSame('import-batch-12', $followUps[0]->last(CorrelationStamp::class)?->getId());
        self::assertSame('cause-1', $followUps[0]->last(CausationStamp::class)?->getId());
    }

    /**
     * The flow context middleware of the application's bus, a handler for \stdClass that dispatches a follow-up
     * \ArrayObject, and a transport for the follow-up.
     */
    private function bus(InMemoryTransport $transport): MessageBus
    {
        /** @var FlowContextMiddleware $flowContext */
        $flowContext = self::getContainer()->get('messenger.middleware.flow_context');
        $handlers = new HandlersLocator([
            \stdClass::class => [function (): void {
                $this->bus?->dispatch(new \ArrayObject());
            }],
        ]);
        $senders = new SendersLocator([\ArrayObject::class => ['follow_up']], new ServiceLocator(['follow_up' => static fn (): InMemoryTransport => $transport]));
        $this->bus = new MessageBus([$flowContext, new SendMessageMiddleware($senders), new HandleMessageMiddleware($handlers)]);

        return $this->bus;
    }
}
