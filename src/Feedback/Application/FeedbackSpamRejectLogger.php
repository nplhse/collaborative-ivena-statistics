<?php

declare(strict_types=1);

namespace App\Feedback\Application;

use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Domain\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class FeedbackSpamRejectLogger
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI container. */
    public function __construct(
        #[Autowire(service: 'monolog.logger')]
        private LoggerInterface $logger,
        private KeyedHash $keyedHash,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    public function logRejected(
        ?User $user,
        ?string $guestEmail,
        ?string $clientIp,
        ?FeedbackSpamCheckResult $spamDecision,
        string $rateLimiterHit,
    ): void {
        $this->countRejected($spamDecision, $rateLimiterHit);
        $this->logger->info('feedback submission rejected as spam', [
            'spam_score' => $spamDecision?->getScore(),
            'spam_reasons' => $spamDecision?->getReasons() ?? [],
            'submitter' => $this->resolveSubmitter($user, $guestEmail),
            'client_ip_hash' => $this->hashClientIp($clientIp),
            'is_authenticated' => $user instanceof User,
            'rate_limiter_hit' => '' !== $rateLimiterHit ? $rateLimiterHit : null,
        ]);
    }

    /**
     * A rate-limited submission counts as `security.rate_limited`, a spam-score reject once per reason as
     * `feedback.spam` (#974). Never the submitter or the message.
     */
    private function countRejected(?FeedbackSpamCheckResult $spamDecision, string $rateLimiterHit): void
    {
        if ('' !== $rateLimiterHit) {
            $this->metrics?->count(MetricCatalog::SECURITY_RATE_LIMITED, ['limiter' => $rateLimiterHit]);

            return;
        }

        $reasons = $spamDecision?->getReasons() ?? [];
        foreach ([] !== $reasons ? $reasons : ['spam_score'] as $reason) {
            $this->metrics?->count(MetricCatalog::FEEDBACK_SPAM, ['decision' => 'rejected', 'reason' => $reason]);
        }
    }

    private function resolveSubmitter(?User $user, ?string $guestEmail): string
    {
        if ($user instanceof User) {
            $id = $user->getId();

            return null !== $id ? \sprintf('user:%d', $id) : 'user:unknown';
        }

        if (null !== $guestEmail && '' !== trim($guestEmail)) {
            return 'guest:'.$this->keyedHash->of('email', mb_strtolower(trim($guestEmail)));
        }

        return 'guest:unknown';
    }

    private function hashClientIp(?string $clientIp): string
    {
        return $this->keyedHash->ofIp($clientIp);
    }
}
