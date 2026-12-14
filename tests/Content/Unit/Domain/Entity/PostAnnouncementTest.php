<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\Domain\Entity;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Only a published post that is visible and was not announced before can be announced (#1486). */
final class PostAnnouncementTest extends TestCase
{
    private const string NOW = '2026-11-22 12:00:00';

    public function testAVisiblePublishedPostCanBeAnnounced(): void
    {
        $post = $this->post(PostStatus::PUBLISHED, new \DateTimeImmutable('2026-11-22 12:00:00'));

        $canBeAnnounced = $post->canBeAnnounced(new \DateTimeImmutable(self::NOW));

        self::assertTrue($canBeAnnounced);
    }

    /**
     * @return iterable<string, array{PostStatus, ?\DateTimeImmutable}>
     */
    public static function postsThatAreNotVisible(): iterable
    {
        yield 'draft' => [PostStatus::DRAFT, new \DateTimeImmutable('2026-11-20 09:00:00')];
        yield 'published without a date' => [PostStatus::PUBLISHED, null];
        yield 'published in the future' => [PostStatus::PUBLISHED, new \DateTimeImmutable('2026-11-22 12:00:01')];
    }

    #[DataProvider('postsThatAreNotVisible')]
    public function testAPostThatIsNotVisibleCannotBeAnnounced(PostStatus $status, ?\DateTimeImmutable $publishedAt): void
    {
        $post = $this->post($status, $publishedAt);

        $canBeAnnounced = $post->canBeAnnounced(new \DateTimeImmutable(self::NOW));

        self::assertFalse($canBeAnnounced);
    }

    public function testAnAnnouncedPostCannotBeAnnouncedAgain(): void
    {
        $post = $this->post(PostStatus::PUBLISHED, new \DateTimeImmutable('2026-11-22 08:00:00'));
        $post->markAnnounced(new \DateTimeImmutable('2026-11-22 10:00:00'));

        $canBeAnnounced = $post->canBeAnnounced(new \DateTimeImmutable(self::NOW));

        self::assertFalse($canBeAnnounced);
    }

    private function post(PostStatus $status, ?\DateTimeImmutable $publishedAt): Post
    {
        return new Post()
            ->setStatus($status)
            ->setPublishedAt($publishedAt);
    }
}
