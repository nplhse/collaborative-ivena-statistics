<?php

declare(strict_types=1);

namespace App\Tests\Notification\Unit\Application\Definition;

use App\Tests\Support\Notification\Type\EmailTestNotification;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Recipient\Recipient;

final class AppNotificationTest extends TestCase
{
    public function testWithoutAPreparedEmailTheMessageIsLeftToNotifier(): void
    {
        $notification = new EmailTestNotification('Subject');

        $message = $notification->asEmailMessage(new Recipient('reader@example.test'));

        self::assertNull($message);
    }

    public function testThePreparedEmailGoesToTheRecipient(): void
    {
        $notification = new EmailTestNotification('Subject')->withEmail(new Email()->subject('Prepared'));

        $message = $notification->asEmailMessage(new Recipient('reader@example.test'));

        self::assertInstanceOf(EmailMessage::class, $message);
        $email = $message->getMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame(['Prepared', ['reader@example.test']], [$email->getSubject(), array_map(static fn (Address $address): string => $address->getAddress(), $email->getTo())]);
    }

    public function testWithEmailLeavesTheOriginalUntouched(): void
    {
        $original = new EmailTestNotification('Subject');

        $original->withEmail(new Email()->subject('Prepared'));

        self::assertNull($original->asEmailMessage(new Recipient('reader@example.test')));
    }
}
