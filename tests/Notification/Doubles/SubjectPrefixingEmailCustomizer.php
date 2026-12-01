<?php

declare(strict_types=1);

namespace App\Tests\Notification\Doubles;

use App\Notification\Application\Contract\NotificationEmailCustomizerInterface;
use App\Notification\Application\Delivery\NotificationEmailContent;
use App\User\Domain\Entity\User;

/**
 * Takes over the email of one type: prefixes the subject, switches the template, replaces the context and adds a header.
 */
final readonly class SubjectPrefixingEmailCustomizer implements NotificationEmailCustomizerInterface
{
    public function __construct(private string $type)
    {
    }

    #[\Override]
    public function supports(string $type): bool
    {
        return $this->type === $type;
    }

    #[\Override]
    public function customize(NotificationEmailContent $content, User $recipient): void
    {
        $content->subject = 'Custom: '.$content->subject;
        $content->htmlTemplate = '@Test/custom.html.twig';
        $content->context = ['custom' => true];
        $content->headers['X-Custom'] = 'yes';
    }
}
