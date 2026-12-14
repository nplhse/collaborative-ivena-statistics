<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Redaction;

use App\Content\Application\Blog\CommentExcerpt;
use App\Content\Domain\Entity\PostComment;
use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\Infrastructure\Audit\AuditedTextRedactor;
use App\User\Domain\Entity\User;
use App\User\Domain\Enum\UserActivityType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Redacts the text of a blog comment on a justified request (ADR 052, section 6). Besides the audit log, the excerpt
 * in the author's "comment created" activity holds a copy of the text; it gets the excerpt of the redacted text.
 */
final readonly class PostCommentRedactor
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private AuditedTextRedactor $redactor,
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the redacted text is empty
     */
    public function redact(PostComment $comment, string $content, RedactionReason $reason, User $actor): void
    {
        $content = trim($content);
        if ('' === $content) {
            throw new \InvalidArgumentException('A redacted comment keeps a text.');
        }

        $this->redactor->redact($comment, 'content', function () use ($comment, $content): void {
            $comment->redact($content, $this->clock->now());
            $this->connection->executeStatement(
                "UPDATE user_activity SET metadata = jsonb_set(metadata::jsonb, '{excerpt}', to_jsonb(CAST(:excerpt AS text)))::json
                 WHERE type = :type AND metadata::jsonb ->> 'commentId' = :id",
                ['excerpt' => CommentExcerpt::from($content), 'type' => UserActivityType::COMMENT_CREATED->value, 'id' => (string) $comment->getId()],
            );
        }, $reason, $actor);
    }
}
