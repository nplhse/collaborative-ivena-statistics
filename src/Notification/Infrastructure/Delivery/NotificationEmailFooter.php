<?php

declare(strict_types=1);

namespace App\Notification\Infrastructure\Delivery;

use App\Notification\Application\Contract\NotificationEmailFooterInterface;
use App\Notification\Application\Definition\NotificationRegistry;
use App\Notification\Application\Definition\UnknownNotificationTypeException;
use App\Notification\Domain\Enum\NotificationChannel;
use App\Shared\Infrastructure\Mail\MailConfig;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Footer texts of the notification emails (#1991): the reason with the type's label and the link to its setting for a
 * type the recipient can switch off, an account note for mandatory or not configurable types, a neutral note for a
 * type that is no longer declared.
 *
 * @psalm-suppress UnusedClass Wired via #[AsAlias] for NotificationEmailFooterInterface.
 */
#[AsAlias(NotificationEmailFooterInterface::class)]
final readonly class NotificationEmailFooter implements NotificationEmailFooterInterface
{
    /**
     * @psalm-suppress PossiblyUnusedMethod Wired by the container.
     */
    public function __construct(
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
        private MailConfig $mailConfig,
        private NotificationRegistry $registry,
    ) {
    }

    /**
     * @return array{text: string, settingsUrl: ?string}
     */
    #[\Override]
    public function footer(string $type, string $locale): array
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
}
