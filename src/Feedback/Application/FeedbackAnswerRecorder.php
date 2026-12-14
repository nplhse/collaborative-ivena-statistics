<?php

declare(strict_types=1);

namespace App\Feedback\Application;

use App\Feedback\Domain\Entity\Feedback;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Records that an administrator answered a feedback entry (#2395). The answer itself is written in the mail
 * program; opening it never changes the entry, only this explicit step does.
 */
final readonly class FeedbackAnswerRecorder
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by Symfony DI container. */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return bool false when nothing changed: quarantined entries are not answered, and an answered entry keeps
     *              its first answer until it is reopened
     */
    public function markAnswered(Feedback $feedback, User $administrator): bool
    {
        if ($feedback->isQuarantined() || $feedback->isAnswered()) {
            return false;
        }

        $feedback->markAnswered($administrator, $this->clock->now());
        $this->entityManager->flush();

        return true;
    }
}
