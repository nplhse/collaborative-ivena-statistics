<?php

declare(strict_types=1);

namespace App\Tests\Notification\Integration\Infrastructure\Delivery;

use App\Notification\Application\Event\NotificationDeliverySent;
use App\Notification\Application\Message\DeliverNotificationMessage;
use App\Notification\Infrastructure\Delivery\NotificationDeliveryStatusSubscriber;
use App\Notification\Infrastructure\Delivery\NotificationEmailFactory;
use App\Notification\Infrastructure\Factory\NotificationFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationTestState;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Envelope as MailerEnvelope;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * Delivery states after the mail transport or the delivery job reported back (ADR 016).
 */
final class NotificationDeliveryStatusSubscriberTest extends DatabaseKernelTestCase
{
    private Connection $connection;

    private NotificationDeliveryStatusSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->subscriber = self::getContainer()->get(NotificationDeliveryStatusSubscriber::class);
    }

    public function testAFailureWithARetryChangesNothing(): void
    {
        $mail = $this->delivery('queued');

        $this->subscriber->onMessageFailed($this->failed($this->emailMessage($mail), willRetry: true));

        self::assertSame(['queued', null], $this->state($mail));
    }

    public function testAFinalTransportFailureFailsTheEmailDelivery(): void
    {
        $mail = $this->delivery('queued');

        $this->subscriber->onMessageFailed($this->failed($this->emailMessage($mail)));

        self::assertSame(['failed', 'transport_failed'], $this->state($mail));
    }

    public function testAFinalJobFailureFailsThePendingDelivery(): void
    {
        $job = $this->delivery('pending');

        $this->subscriber->onMessageFailed($this->failed(new DeliverNotificationMessage($job)));

        self::assertSame(['failed', 'delivery_job_failed'], $this->state($job));
    }

    public function testASentDeliveryStaysSentAfterALateFailure(): void
    {
        $sent = $this->delivery('sent');

        $this->subscriber->onMessageFailed($this->failed(new DeliverNotificationMessage($sent)));

        self::assertSame(['sent', null], $this->state($sent));
    }

    #[DataProvider('foreignMessages')]
    public function testFailuresOfOtherMessagesChangeNoDelivery(object $message): void
    {
        $queued = $this->delivery('queued');

        $this->subscriber->onMessageFailed($this->failed($message));

        self::assertSame(['queued', null], $this->state($queued));
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function foreignMessages(): iterable
    {
        yield 'email without delivery header' => [new SendEmailMessage(new Email())];
        yield 'raw email' => [new SendEmailMessage(new RawMessage('raw'))];
        yield 'any other message' => [new \stdClass()];
    }

    public function testAnAcceptedEmailMarksTheDeliverySent(): void
    {
        $mail = $this->delivery('queued');

        $this->subscriber->onSent($this->sentEmail($mail));

        self::assertSame(['sent', null], $this->state($mail));
    }

    public function testAnAcceptedEmailIsAnnouncedOnce(): void
    {
        $mail = $this->delivery('queued');
        $announced = $this->recordSentAnnouncements();
        $this->subscriber->onSent($this->sentEmail($mail));

        $this->subscriber->onSent($this->sentEmail($mail));

        self::assertSame([$mail], array_map(static fn (NotificationDeliverySent $event): int => $event->deliveryId, $announced->getArrayCopy()));
    }

    public function testAnAcceptedEmailWithoutDeliveryHeaderChangesNothing(): void
    {
        $mail = $this->delivery('queued');
        $email = new Email()->from('no-reply@example.test')->to('owner@example.test')->subject('Test')->text('Body');

        $this->subscriber->onSent(new SentMessageEvent(new SentMessage($email, new MailerEnvelope(new Address('no-reply@example.test'), [new Address('owner@example.test')]))));

        self::assertSame(['queued', null], $this->state($mail));
    }

    /**
     * @return \ArrayObject<int, NotificationDeliverySent>
     */
    private function recordSentAnnouncements(): \ArrayObject
    {
        /** @var \ArrayObject<int, NotificationDeliverySent> $announced */
        $announced = new \ArrayObject();
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            NotificationDeliverySent::class,
            static function (NotificationDeliverySent $event) use ($announced): void {
                $announced->append($event);
            },
        );

        return $announced;
    }

    private function delivery(string $status): int
    {
        return new NotificationTestState($this->connection)->addEmailDelivery(NotificationFactory::createOne(['inAppVisible' => false]), $status);
    }

    private function emailMessage(int $deliveryId): SendEmailMessage
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader(NotificationEmailFactory::DELIVERY_ID_HEADER, (string) $deliveryId);

        return new SendEmailMessage($email);
    }

    private function sentEmail(int $deliveryId): SentMessageEvent
    {
        $email = new Email()->from('no-reply@example.test')->to('owner@example.test')->subject('Test')->text('Body');
        $email->getHeaders()->addTextHeader(NotificationEmailFactory::DELIVERY_ID_HEADER, (string) $deliveryId);

        return new SentMessageEvent(new SentMessage($email, new MailerEnvelope(new Address('no-reply@example.test'), [new Address('owner@example.test')])));
    }

    private function failed(object $message, bool $willRetry = false): WorkerMessageFailedEvent
    {
        $event = new WorkerMessageFailedEvent(new Envelope($message), 'async_mail', new \RuntimeException('SMTP said no'));
        if ($willRetry) {
            $event->setForRetry();
        }

        return $event;
    }

    /**
     * @return array{string, string|null}
     */
    private function state(int $deliveryId): array
    {
        $row = $this->connection->fetchAssociative('SELECT status, reason_code FROM notification_delivery WHERE id = ?', [$deliveryId]);
        self::assertIsArray($row);

        return [(string) $row['status'], null === $row['reason_code'] ? null : (string) $row['reason_code']];
    }
}
