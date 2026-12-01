<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Delivery;

use App\Notification\Application\Contract\NotificationEmailCustomizerInterface;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Definition\UnknownNotificationTypeException;
use App\Notification\Application\Delivery\NotificationEmailContent;
use App\Notification\Application\Inbox\InboxEntry;
use App\Notification\Domain\Enum\NotificationChannel;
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
 * ".email.action" (the button, named after the page it opens). The tone comes from {@see AppNotification::emailTone()}.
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
    ) {
    }

    public function create(int $deliveryId, string $type, InboxEntry $entry, User $recipient): TemplatedEmail
    {
        $locale = $this->localeResolver->resolveForUser($recipient);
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
                'inboxUrl' => $this->urlGenerator->generate('app_notification_index', [], UrlGeneratorInterface::ABSOLUTE_URL),
                ...$this->emailBlocks($type, $entry, $locale),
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
                'emailFooter' => $this->footer($type, $locale),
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
    private function emailBlocks(string $type, InboxEntry $entry, string $locale): array
    {
        $blocks = [
            'emailTone' => $this->tone($type, $entry->parameters),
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

    /**
     * @return array{text: string, settingsUrl: ?string}
     */
    private function footer(string $type, string $locale): array
    {
        try {
            $definition = $this->registry->get($type);
        } catch (UnknownNotificationTypeException) {
            // A delivery of a type that is no longer declared still goes out, without reason and link.
            return [
                'text' => $this->translator->trans('notification.email.footer.generic', ['app' => $this->mailConfig->appName], 'notification', $locale),
                'settingsUrl' => null,
            ];
        }

        if (!$definition->configurable || \in_array(NotificationChannel::Email, $definition->mandatoryChannels, true)) {
            return [
                'text' => $this->translator->trans('notification.email.footer.account', ['app' => $this->mailConfig->appName], 'notification', $locale),
                'settingsUrl' => null,
            ];
        }

        $label = $this->translator->trans($definition->labelKey(), [], $definition->translationDomain, $locale);
        $settingsUrl = $this->urlGenerator->generate('app_settings_notifications', ['type' => $type], UrlGeneratorInterface::ABSOLUTE_URL);

        return [
            'text' => $this->translator->trans('notification.email.footer.reason', ['app' => $this->mailConfig->appName, 'label' => $label], 'notification', $locale),
            'settingsUrl' => $settingsUrl.'#notification-type-'.$type,
        ];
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
