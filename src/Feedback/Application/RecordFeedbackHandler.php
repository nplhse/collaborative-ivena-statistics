<?php

declare(strict_types=1);

namespace App\Feedback\Application;

use App\Feedback\Application\Event\FeedbackReceived;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Stores a submission that passed the spam check. Quarantined entries are classified before they are
 * stored and never dispatch {@see FeedbackReceived}, so they cannot trigger an immediate notification.
 */
final readonly class RecordFeedbackHandler
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private EventDispatcherInterface $eventDispatcher,
        private ClockInterface $clock,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    /**
     * @param array<string, mixed>|null $context
     */
    public function execute(
        FeedbackCategory $category,
        string $message,
        ?string $guestEmail,
        ?User $submittedBy,
        string $pageUrl,
        ?string $routeName,
        ?array $context,
        ?string $userAgent,
        ?string $appVersion,
        FeedbackSpamCheckResult $spamCheck,
    ): void {
        if ($spamCheck->isRejected()) {
            throw new \LogicException('Rejected feedback submissions are never stored.');
        }

        $pageUrl = $this->truncate($pageUrl, 2048);
        $userAgent = null !== $userAgent ? $this->truncate($userAgent, 4096) : null;
        $appVersion = null !== $appVersion ? $this->truncate($appVersion, 64) : null;

        $feedback = new Feedback()
            ->setCategory($category)
            ->setMessage($message)
            ->setGuestEmail($guestEmail)
            ->setSubmittedBy($submittedBy)
            ->setPageUrl($pageUrl)
            ->setRouteName($routeName)
            ->setContext($context)
            ->setUserAgent($userAgent)
            ->setAppVersion($appVersion)
            ->setMessageFingerprint(FeedbackMessageFingerprint::fromMessage($message));

        if ($spamCheck->isQuarantined()) {
            $reasons = [] !== $spamCheck->getReasons() ? $spamCheck->getReasons() : ['spam_score'];
            $feedback->quarantine($reasons, $spamCheck->getScore(), null, $this->clock->now());
            foreach ($reasons as $reason) {
                $this->metrics?->count(MetricCatalog::FEEDBACK_SPAM, ['decision' => 'quarantined', 'reason' => $reason]);
            }
        }

        $this->entityManager->persist($feedback);
        $this->entityManager->flush();

        $feedbackId = $feedback->getId();
        if (null !== $feedbackId && !$feedback->isQuarantined()) {
            $this->eventDispatcher->dispatch(new FeedbackReceived($feedbackId));
        }
    }

    /**
     * Cuts to at most $max characters (like the varchar columns), never inside a multibyte character (#1909).
     */
    private function truncate(string $value, int $max): string
    {
        if (mb_strlen($value) <= $max) {
            return $value;
        }

        return mb_substr($value, 0, $max - 1).'…';
    }
}
