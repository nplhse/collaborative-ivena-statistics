<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Redaction;

use App\Content\Domain\Entity\PostComment;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Redaction\PostCommentRedactor;
use App\Shared\Application\Redaction\RedactionReason;
use App\Shared\Infrastructure\Audit\AuditedTextRedactor;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\UserActivity;
use App\User\Domain\Enum\UserActivityType;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Redaction of a blog comment (ADR 052, section 6): the removed text is kept in no audit entry, neither a new one nor
 * the one that created the comment, and one `comment.redacted` entry records entity, actor, time and reason. The
 * author's activity excerpt follows the redacted text.
 */
#[CoversClass(PostCommentRedactor::class)]
#[CoversClass(AuditedTextRedactor::class)]
final class PostCommentRedactorTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private const string PHONE = '0171 5550123';

    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new \DateTimeImmutable('2026-12-10 10:00:00'));
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testTheRemovedTextIsInNoAuditEntryAndTheRedactionIsRecorded(): void
    {
        $comment = $this->comment('Interesting numbers. Call me at '.self::PHONE.'.');
        $commentId = (string) $comment->getId();
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'admin']);
        self::assertSame(1, $this->auditEntriesContaining(self::PHONE), 'the entry that created the comment holds the text');

        self::getContainer()->get(PostCommentRedactor::class)->redact($comment, '  Interesting numbers.  ', RedactionReason::ContactDetails, $admin);

        $stored = $this->connection->fetchAssociative('SELECT content, redacted_at FROM post_comment WHERE id = :id', ['id' => $commentId]);
        self::assertSame(['content' => 'Interesting numbers.', 'redacted_at' => '2026-12-10 10:00:00'], $stored);
        self::assertSame(0, $this->auditEntriesContaining(self::PHONE));
        self::assertSame(0, $this->auditEntriesContaining('Interesting numbers'), 'neither the removed nor the new text');

        $entry = $this->connection->fetchAssociative(
            "SELECT actor_id, occurred_at, changes, metadata FROM audit_log WHERE intent = 'comment.redacted' AND entity_class = :class AND entity_id = :id",
            ['class' => PostComment::class, 'id' => $commentId],
        );
        self::assertIsArray($entry);
        self::assertSame($admin->getId(), $entry['actor_id']);
        self::assertSame('2026-12-10 10:00:00', $entry['occurred_at']);
        self::assertSame('[]', $entry['changes']);
        $metadata = json_decode((string) $entry['metadata'], true);
        self::assertSame(AuditEntry::INTENT_COMMENT_REDACTED, $metadata['intent']);
        self::assertSame(['reason' => 'contact_details', 'erased_entries' => 1], $metadata['intent_metadata']);
    }

    public function testTheActivityExcerptOfTheCommentFollowsTheRedactedText(): void
    {
        $comment = $this->comment('Reach me at '.self::PHONE.'.');
        $otherComment = $this->comment('Another comment.');
        $this->activity((int) $comment->getId(), 'Reach me at '.self::PHONE.'.');
        $this->activity((int) $otherComment->getId(), 'Another comment.');

        self::getContainer()->get(PostCommentRedactor::class)->redact($comment, 'Reach me through the forum.', RedactionReason::ContactDetails, UserFactory::new()->asAdmin()->create());

        $excerpts = $this->connection->fetchFirstColumn("SELECT metadata::jsonb ->> 'excerpt' FROM user_activity ORDER BY id");
        self::assertSame(['Reach me through the forum.', 'Another comment.'], $excerpts);
    }

    public function testAnEmptyTextIsRefusedAndNothingChanges(): void
    {
        $comment = $this->comment('Call '.self::PHONE.'.');

        try {
            self::getContainer()->get(PostCommentRedactor::class)->redact($comment, '   ', RedactionReason::Other, UserFactory::new()->asAdmin()->create());
            self::fail('An empty text must be refused.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(1, $this->auditEntriesContaining(self::PHONE));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM audit_log WHERE intent = 'comment.redacted'"));
    }

    private function comment(string $content): PostComment
    {
        $author = UserFactory::createOne();

        return PostCommentFactory::createOne([
            'content' => $content,
            'author' => $author,
            'createdBy' => $author,
            'post' => PostFactory::createOne(['createdBy' => $author]),
        ]);
    }

    private function activity(int $commentId, string $excerpt): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new UserActivity(
            UserFactory::createOne(),
            UserActivityType::COMMENT_CREATED,
            new \DateTimeImmutable('2026-12-01 10:00:00'),
            'comment-'.$commentId,
            ['commentId' => $commentId, 'postTitle' => 'A post', 'postSlug' => 'a-post', 'excerpt' => $excerpt],
        ));
        $entityManager->flush();
    }

    private function auditEntriesContaining(string $text): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE changes::text LIKE :text OR metadata::text LIKE :text',
            ['text' => '%'.$text.'%'],
        );
    }
}
