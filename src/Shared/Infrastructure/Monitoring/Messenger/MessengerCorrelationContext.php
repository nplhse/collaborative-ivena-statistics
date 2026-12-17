<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Messenger;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Sentry\State\HubInterface;
use Sentry\State\Scope;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

/**
 * Puts the correlation id of the message a worker handles (#2701) into log records (`extra.correlation_id`), onto
 * the Sentry scope (tag `messenger.correlation_id`) and, through JobRunRecorder, into `job_run.correlation_id`, so the
 * steps of one background run can be found together.
 * Messages handled synchronously, in a web request or a console command, are not tagged.
 *
 * The listeners run after Sentry's MessengerListener (priority 50): on "received" after it may have opened a scope
 * for the message, on "handled" and "failed" after it captured the error, so the error event still carries the tag.
 * The id is forgotten only after SendFailedMessageToFailureTransportListener (priority -100), so its log line keeps it.
 *
 * @psalm-suppress UnusedClass Registered via #[AsEventListener] and #[AsMonologProcessor].
 */
final class MessengerCorrelationContext
{
    public const string LOG_KEY = 'correlation_id';

    public const string SENTRY_TAG = 'messenger.correlation_id';

    private ?string $correlationId = null;

    public function __construct(
        private readonly HubInterface $hub,
    ) {
    }

    /** The correlation id of the message the worker handles now, null outside of a worker handling. */
    public function correlationId(): ?string
    {
        return $this->correlationId;
    }

    #[AsEventListener]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $correlationId = $event->getEnvelope()->last(CorrelationStamp::class)?->getId();
        $this->correlationId = $correlationId;

        $this->hub->configureScope(static function (Scope $scope) use ($correlationId): void {
            if (null === $correlationId) {
                $scope->removeTag(self::SENTRY_TAG);

                return;
            }

            $scope->setTag(self::SENTRY_TAG, $correlationId);
        });
    }

    #[AsEventListener(WorkerMessageHandledEvent::class, priority: -200)]
    #[AsEventListener(WorkerMessageFailedEvent::class, priority: -200)]
    public function onFinished(): void
    {
        $this->correlationId = null;

        $this->hub->configureScope(static function (Scope $scope): void {
            $scope->removeTag(self::SENTRY_TAG);
        });
    }

    #[AsMonologProcessor]
    public function __invoke(LogRecord $record): LogRecord
    {
        if (null === $this->correlationId) {
            return $record;
        }

        return $record->with(extra: [...$record->extra, self::LOG_KEY => $this->correlationId]);
    }
}
