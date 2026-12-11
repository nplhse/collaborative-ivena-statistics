<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Mail;

use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;

/**
 * Counts mails handed to the mail server and failed attempts (#974), for transactional and notification mails alike.
 * A failed attempt is retried by Messenger (`async_mail`); the retries show in `messenger.messages`. Nothing of the
 * mail (recipient, subject, kind) is sent.
 *
 * @psalm-suppress UnusedClass
 */
final readonly class MailMetricSubscriber
{
    public function __construct(
        private OperationalMetrics $metrics,
    ) {
    }

    /** @psalm-suppress UnusedParam The event type registers the listener. */
    #[AsEventListener]
    public function onSent(SentMessageEvent $event): void
    {
        $this->metrics->count(MetricCatalog::MAIL_SENT);
    }

    /** @psalm-suppress UnusedParam The event type registers the listener. */
    #[AsEventListener]
    public function onFailed(FailedMessageEvent $event): void
    {
        $this->metrics->count(MetricCatalog::MAIL_FAILED);
    }
}
