<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Adapter;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Adapter\DoctrineUserActivityBackfillContentSource;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\Activity\UserActivityBackfillCommentRecord;
use App\User\Application\Activity\UserActivityBackfillPostRecord;
use App\User\Application\Contract\UserActivityBackfillContentSourceInterface;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The posts and comments the activity backfill replays. "Now" is 2026-05-15 10:00:
 *
 * "Spring update" by ben, published 2026-05-01; "Release notes" by anna, published 2026-05-10; a draft and a post
 * scheduled for 2026-05-20, both by anna. Comments: anna on "Spring update" (05-11), ben on "Release notes" (05-12),
 * ben on the draft and on the scheduled post.
 */
final class DoctrineUserActivityBackfillContentSourceTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    private User $anna;
    private User $ben;
    private Post $spring;
    private Post $release;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $this->anna = UserFactory::createOne(['username' => 'anna']);
        $this->ben = UserFactory::createOne(['username' => 'ben']);
        $this->release = $this->post($this->anna, 'Release notes', 'release-notes', PostStatus::PUBLISHED, new \DateTimeImmutable('2026-05-10 09:00:00'));
        $this->spring = $this->post($this->ben, 'Spring update', 'spring-update', PostStatus::PUBLISHED, new \DateTimeImmutable('2026-05-01 09:00:00'));
        $draft = $this->post($this->anna, 'Draft', 'draft', PostStatus::DRAFT, null);
        $scheduled = $this->post($this->anna, 'Scheduled', 'scheduled', PostStatus::PUBLISHED, new \DateTimeImmutable('2026-05-20 09:00:00'));
        $this->comment($this->ben, $this->release, '<p>Great   work,</p> <b>thanks</b>!', '2026-05-12 08:00:00');
        $this->comment($this->anna, $this->spring, 'Looking forward to it.', '2026-05-11 08:00:00');
        $this->comment($this->ben, $draft, 'On a draft.', '2026-05-13 08:00:00');
        $this->comment($this->ben, $scheduled, 'On a scheduled post.', '2026-05-14 08:00:00');
    }

    public function testPublishedPostsAreThePostsVisibleNowInPublishingOrder(): void
    {
        $source = $this->source();

        $records = $source->publishedPosts();

        self::assertEquals([
            new UserActivityBackfillPostRecord((int) $this->ben->getId(), (int) $this->spring->getId(), 'Spring update', 'spring-update', new \DateTimeImmutable('2026-05-01 09:00:00')),
            new UserActivityBackfillPostRecord((int) $this->anna->getId(), (int) $this->release->getId(), 'Release notes', 'release-notes', new \DateTimeImmutable('2026-05-10 09:00:00')),
        ], $records);
    }

    public function testAPublishedPostWithoutTitleIsLeftOut(): void
    {
        // The database allows an empty title; only validation prevents it.
        $this->post($this->anna, '', 'untitled', PostStatus::PUBLISHED, new \DateTimeImmutable('2026-05-12 09:00:00'));
        $source = $this->source();

        $records = $source->publishedPosts();

        self::assertSame(['Spring update', 'Release notes'], array_map(static fn (UserActivityBackfillPostRecord $record): string => $record->title, $records));
    }

    public function testCommentsAreTheCommentsOnVisiblePostsInTheOrderTheyWereWritten(): void
    {
        $source = $this->source();

        $records = $source->commentsOnPublishedPosts();

        self::assertCount(2, $records);
        self::assertSame(
            [[(int) $this->anna->getId(), 'Spring update', 'spring-update'], [(int) $this->ben->getId(), 'Release notes', 'release-notes']],
            array_map(static fn (UserActivityBackfillCommentRecord $record): array => [$record->userId, $record->postTitle, $record->postSlug], $records),
        );
        self::assertEquals(new \DateTimeImmutable('2026-05-11 08:00:00'), $records[0]->createdAt);
    }

    public function testACommentRecordCarriesThePlainTextExcerpt(): void
    {
        $source = $this->source();

        $records = $source->commentsOnPublishedPosts();

        self::assertSame('Great work, thanks!', $records[1]->excerpt);
    }

    private function source(): UserActivityBackfillContentSourceInterface
    {
        $source = self::getContainer()->get(UserActivityBackfillContentSourceInterface::class);
        self::assertInstanceOf(DoctrineUserActivityBackfillContentSource::class, $source);

        return $source;
    }

    private function post(User $author, string $title, string $slug, PostStatus $status, ?\DateTimeImmutable $publishedAt): Post
    {
        return PostFactory::createOne([
            'title' => $title,
            'slug' => $slug,
            'status' => $status,
            'publishedAt' => $publishedAt,
            'createdBy' => $author,
        ]);
    }

    private function comment(User $author, Post $post, string $content, string $createdAt): void
    {
        PostCommentFactory::createOne([
            'author' => $author,
            'createdBy' => $author,
            'post' => $post,
            'content' => $content,
            'createdAt' => new \DateTimeImmutable($createdAt),
        ]);
    }
}
