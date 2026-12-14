<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Infrastructure\Factory;

use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Factory\PostTagFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The default creation dates of posts, comments, tags and categories count from the mocked clock, not from the real
 * time (#2217): up to a year before it, and a post is never created after it is published.
 */
final class ClockRelativeContentFactoryDatesTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    // Far from the real time: defaults counted from the real time would fail at once.
    private const string MOCKED_NOW = '2015-06-01 09:00:00';

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime(self::MOCKED_NOW);
        UserFactory::createOne();
    }

    public function testAPostIsCreatedWithinTheYearBeforeItIsPublished(): void
    {
        foreach (PostFactory::createMany(10) as $post) {
            $publishedAt = $post->getPublishedAt();
            self::assertEquals(new \DateTimeImmutable(self::MOCKED_NOW)->modify('-1 day'), $publishedAt);
            self::assertNotNull($publishedAt);
            $this->assertWithinYearBefore($publishedAt, $post->getCreatedAt());
        }
    }

    public function testCommentsTagsAndCategoriesAreCreatedWithinTheYearBeforeTheMockedClock(): void
    {
        PostFactory::createOne();
        $now = new \DateTimeImmutable(self::MOCKED_NOW);

        foreach (PostCommentFactory::createMany(10) as $comment) {
            $this->assertWithinYearBefore($now, $comment->getCreatedAt());
        }
        foreach (PostTagFactory::createMany(10) as $tag) {
            $this->assertWithinYearBefore($now, $tag->getCreatedAt());
        }
        foreach (PostCategoryFactory::createMany(10) as $category) {
            $this->assertWithinYearBefore($now, $category->getCreatedAt());
        }
    }

    private function assertWithinYearBefore(\DateTimeImmutable $before, \DateTimeImmutable $createdAt): void
    {
        self::assertLessThanOrEqual($before, $createdAt);
        self::assertGreaterThanOrEqual($before->modify('-365 days'), $createdAt);
    }
}
