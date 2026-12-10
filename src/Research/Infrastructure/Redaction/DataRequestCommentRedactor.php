<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Redaction;

use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Exception\DataRequestException;
use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\Infrastructure\Audit\AuditedTextRedactor;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;

/**
 * Redacts the body of a comment on a data extract request on a justified request (ADR 052, section 6). The body is
 * stored nowhere else than in the comment and its audit entries.
 */
final readonly class DataRequestCommentRedactor
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private AuditedTextRedactor $redactor,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws DataRequestException when the redacted body is empty or too long
     */
    public function redact(DataRequestComment $comment, string $body, RedactionReason $reason, User $actor): void
    {
        $this->redactor->redact(
            $comment,
            'body',
            fn () => $comment->redact($body, $this->clock->now()),
            $reason,
            $actor,
        );
    }
}
