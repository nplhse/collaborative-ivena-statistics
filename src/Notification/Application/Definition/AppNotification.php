<?php

declare(strict_types=1);

namespace App\Notification\Application\Definition;

use Symfony\Component\Mime\Email;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Notification\EmailNotificationInterface;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Recipient\EmailRecipientInterface;

/**
 * Base class for every notification type. Subclasses carry the {@see NotificationDefinition} attribute
 * and are collected into the {@see NotificationRegistry} at container compile time.
 *
 * For an email delivery the delivery handler creates an instance of the type, attaches the email it
 * built from the stored entry and hands it to Symfony Notifier with exactly the email channel (ADR 016).
 *
 * @psalm-consistent-constructor Types are instantiated by class name with Notifier's constructor.
 */
abstract class AppNotification extends Notification implements EmailNotificationInterface
{
    private ?Email $email = null;

    /**
     * The tone of this type's email (#1991): "success", "info", "warning" or "danger" set the colored stripe and the
     * symbol of the shared email layout; null shows neither. Decided from the stored parameters, e.g. approved or
     * rejected. The texts of the email come from optional translation keys, see NotificationEmailFactory.
     *
     * @param array<string, scalar|null> $parameters
     */
    public static function emailTone(array $parameters): ?string
    {
        return null;
    }

    /**
     * The parameters of this type's texts for one reader, in the reader's locale: the request locale in the inbox and
     * the toasts, the recipient's locale in the email (#2742). Stored parameters are raw values; the texts format
     * numbers and dates with ICU ("{count, number}", "{date, date, ::yMMMd}"). A type overrides this only for a value
     * ICU cannot format, e.g. a byte size with its unit.
     *
     * @param array<string, scalar|null> $parameters
     *
     * @return array<string, scalar|null>
     */
    public static function displayParameters(array $parameters, string $locale): array
    {
        return $parameters;
    }

    public function withEmail(Email $email): static
    {
        $notification = clone $this;
        $notification->email = $email;

        return $notification;
    }

    #[\Override]
    public function asEmailMessage(EmailRecipientInterface $recipient, ?string $transport = null): ?EmailMessage
    {
        if (!$this->email instanceof Email) {
            return null;
        }

        return new EmailMessage((clone $this->email)->to($recipient->getEmail()));
    }
}
