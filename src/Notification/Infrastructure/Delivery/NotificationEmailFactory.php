<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Delivery;

use App\Notification\Application\Contract\NotificationEmailCustomizerInterface;
use App\Notification\Application\Contract\NotificationEmailFooterInterface;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Definition\UnknownNotificationTypeException;
use App\Notification\Application\Delivery\NotificationEmailContent;
use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Infrastructure\Query\NotificationSubjectResolver;
use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Mail\MailConfig;
use App\User\Domain\Entity\User;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the email of one delivery from the stored entry, in the recipient's locale: the generic
 * notification email (title, message, link) unless a customizer of the owning context takes over.
 * The delivery id travels in a header, so the mail events can update the delivery.
 *
 * The generic email takes its texts from optional translation keys of the type, next to "{type}.title" and
 * "{type}.message" in the domain of the definition: "{type}.email.heading" (shorter heading than the title, which
 * stays the subject), ".email.message" (the text of the email instead of the inbox message), ".email.highlight_label"
 * and ".email.highlight" (the one fact the email is about, in a box) with an optional line ".email.highlight_details",
 * ".email.note" (where to go next) and
 * ".email.action" (the button, named after the page it opens). The tone comes from {@see AppNotification::emailTone()}
 * with the stored parameters; the texts and the customizers get the parameters of
 * {@see AppNotification::displayParameters()} in the recipient's locale.
 *
 * Every template extends the shared email layout (#1991). After the customizers the factory adds what the
 * layout needs, so a customizer that replaces the context cannot drop it: the greeting name and the footer,
 * which says why the recipient gets this email and, for emails they can switch off, links to the setting
 * of this type.
 */
final readonly class NotificationEmailFactory
{
    public const string DELIVERY_ID_HEADER = 'X-Notification-Delivery-Id';

    public const string DEFAULT_TEMPLATE = '@Notification/email/notification.html.twig';

    /**
     * @param iterable<NotificationEmailCustomizerInterface> $customizers
     *
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private MailConfig $mailConfig,
        private LocaleResolver $localeResolver,
        private NotificationRegistry $registry,
        #[AutowireIterator(NotificationEmailCustomizerInterface::TAG)]
        private iterable $customizers,
        private NotificationEmailFooterInterface $footer,
        private NotificationSubjectResolver $subjects,
    ) {
    }

    public function create(int $deliveryId, string $type, InboxEntry $entry, User $recipient): TemplatedEmail
    {
        $locale = $this->localeResolver->resolveForUser($recipient);
        $entry = $this->subjects->resolve([$entry], $locale)[0];
        $tone = $this->tone($type, $entry->parameters);
        $entry = $entry->withParameters($this->registry->displayParameters($type, $entry->parameters, $locale));
        $title = $this->translator->trans($entry->titleKey, $entry->parameters, $entry->translationDomain, $locale);

        $content = new NotificationEmailContent(
            type: $type,
            locale: $locale,
            parameters: $entry->parameters,
            subject: $title,
            htmlTemplate: self::DEFAULT_TEMPLATE,
            context: [
                'title' => $title,
                'message' => $this->optionalText($type.'.email.message', $entry, $locale)
                    ?? $this->translator->trans($entry->messageKey, $entry->parameters, $entry->translationDomain, $locale),
                'actionUrl' => $this->actionUrl($entry),
                ...$this->emailBlocks($type, $tone, $entry, $locale),
            ],
        );

        foreach ($this->customizers as $customizer) {
            if ($customizer->supports($type)) {
                $customizer->customize($content, $recipient);
            }
        }

        $email = new TemplatedEmail()
            ->from(new Address($this->mailConfig->fromEmail, $this->mailConfig->fromName))
            ->locale($locale)
            ->subject($content->subject)
            ->htmlTemplate($content->htmlTemplate)
            ->context([
                'greetingName' => $recipient->getUsername(),
                ...$content->context,
                'emailFooter' => $this->footer->footer($type, $locale),
            ]);

        $replyTo = $this->mailConfig->replyTo();
        if (null !== $replyTo) {
            $email->replyTo($replyTo);
        }

        foreach ($content->headers as $name => $value) {
            $email->getHeaders()->addTextHeader($name, $value);
        }
        $email->getHeaders()->addTextHeader(self::DELIVERY_ID_HEADER, (string) $deliveryId);

        return $email;
    }

    /**
     * Tone and the optional texts of the generic email; keys without a translation are left out.
     *
     * @return array<string, mixed>
     */
    private function emailBlocks(string $type, ?string $tone, InboxEntry $entry, string $locale): array
    {
        $blocks = [
            'emailTone' => $tone,
            'heading' => $this->optionalText($type.'.email.heading', $entry, $locale),
            'note' => $this->optionalText($type.'.email.note', $entry, $locale),
            'actionLabel' => $this->optionalText($type.'.email.action', $entry, $locale),
        ];

        $highlight = $this->optionalText($type.'.email.highlight', $entry, $locale);
        if (null !== $highlight) {
            $blocks['highlight'] = [
                'label' => $this->optionalText($type.'.email.highlight_label', $entry, $locale) ?? '',
                'value' => $highlight,
                'details' => $this->optionalText($type.'.email.highlight_details', $entry, $locale),
            ];
        }

        return array_filter($blocks, static fn (mixed $value): bool => null !== $value);
    }

    /**
     * @param array<string, scalar|null> $parameters
     */
    private function tone(string $type, array $parameters): ?string
    {
        try {
            return $this->registry->className($type)::emailTone($parameters);
        } catch (UnknownNotificationTypeException) {
            return null;
        }
    }

    private function optionalText(string $key, InboxEntry $entry, string $locale): ?string
    {
        if (!$this->translator instanceof TranslatorBagInterface
            || !$this->translator->getCatalogue($locale)->has($key, $entry->translationDomain)) {
            return null;
        }

        return $this->translator->trans($key, $entry->parameters, $entry->translationDomain, $locale);
    }

    private function actionUrl(InboxEntry $entry): ?string
    {
        if (null === $entry->actionRoute) {
            return null;
        }

        try {
            return $this->urlGenerator->generate($entry->actionRoute, $entry->actionParameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RoutingException) {
            return null;
        }
    }
}
