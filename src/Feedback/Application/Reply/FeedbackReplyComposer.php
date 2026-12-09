<?php

declare(strict_types=1);

namespace App\Feedback\Application\Reply;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\User\Domain\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Prepares the reply to a feedback entry (#2395) in the recipient's language: the user's locale, or the
 * application's default locale for guests (and for users without a locale). Uses the complete message, never
 * the shortened {@see \App\Feedback\Application\FeedbackMailPreview}.
 */
final readonly class FeedbackReplyComposer
{
    /** Dates in the reply are shown in the platform's time zone, as everywhere else. */
    private const string TIMEZONE = 'Europe/Berlin';

    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI container. */
    public function __construct(
        private TranslatorInterface $translator,
        #[Autowire(param: 'app.title')]
        private string $platformName,
        #[Autowire(env: 'APP_URL')]
        private string $platformUrl,
        #[Autowire(param: 'kernel.default_locale')]
        private string $defaultLocale,
    ) {
    }

    /** Null for quarantined entries: suspected spam is never answered from the admin area. */
    public function compose(Feedback $feedback): ?FeedbackReply
    {
        if ($feedback->isQuarantined()) {
            return null;
        }

        $user = $feedback->getSubmittedBy();
        $locale = $this->localeOf($user);
        $createdAt = $feedback->getCreatedAt()->setTimezone(new \DateTimeZone(self::TIMEZONE));
        $date = $createdAt->format(str_starts_with($locale, 'de') ? 'd.m.Y' : 'Y-m-d');
        $category = $feedback->getCategory();

        $header = [
            $this->translator->trans('feedback.reply.heading', [
                'platform' => $this->platformName,
                'date' => $date,
                'time' => $createdAt->format('H:i'),
            ], 'feedback', $locale),
        ];
        if ($category instanceof FeedbackCategory) {
            $header[] = $this->translator->trans('feedback.reply.category', [
                'category' => $this->translator->trans('feedback.category.'.$category->value, [], 'feedback', $locale),
            ], 'feedback', $locale);
        }
        $header[] = $this->translator->trans('feedback.reply.page', ['path' => $feedback->getPagePath()], 'feedback', $locale);

        $platformUrl = rtrim(trim($this->platformUrl), '/');

        return new FeedbackReply(
            recipient: $this->recipientOf($feedback, $user),
            locale: $locale,
            subject: $this->translator->trans('feedback.reply.subject', [
                'platform' => $this->platformName,
                'id' => (string) $feedback->getId(),
                'date' => $date,
            ], 'feedback', $locale),
            header: $header,
            message: str_replace(["\r\n", "\r"], "\n", (string) $feedback->getMessage()),
            closing: array_values(array_filter([$this->platformName, $platformUrl], static fn (string $line): bool => '' !== $line)),
        );
    }

    private function localeOf(?User $user): string
    {
        $locale = $user?->getLocale();

        return null === $locale || '' === $locale ? $this->defaultLocale : $locale;
    }

    private function recipientOf(Feedback $feedback, ?User $user): ?string
    {
        $email = trim($user?->getEmail() ?? $feedback->getGuestEmail() ?? '');

        return '' === $email ? null : $email;
    }
}
