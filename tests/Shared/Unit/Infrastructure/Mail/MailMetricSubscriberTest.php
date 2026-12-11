<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Mail;

use App\Shared\Infrastructure\Mail\MailMetricSubscriber;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class MailMetricSubscriberTest extends TestCase
{
    public function testCountsSentAndFailedMailsWithoutAnythingOfTheMail(): void
    {
        $sent = [];
        $subscriber = new MailMetricSubscriber(new OperationalMetrics(
            new SentryMonitoringSettings('https://key@o1.ingest.de.sentry.io/2'),
            new NullLogger(),
            static function (string $type, string $name, int|float $value, array $attributes) use (&$sent): void {
                $sent[] = [$name, $attributes];
            },
        ));
        $email = new Email()->from('app@example.test')->to('jdoe@example.test')->subject('Reset')->text('x');

        $subscriber->onSent(new SentMessageEvent(new SentMessage($email, new Envelope(new Address('app@example.test'), [new Address('jdoe@example.test')]))));
        $subscriber->onFailed(new FailedMessageEvent($email, new \RuntimeException('smtp down')));

        self::assertSame([['mail.sent', []], ['mail.failed', []]], $sent);
    }
}
