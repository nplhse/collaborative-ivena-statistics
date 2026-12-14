<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Repository;

use App\Content\Infrastructure\Factory\PostCommentFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Repository\PostCommentRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;

/**
 * The comment counts of the blog lists (#1655): one grouped query for all listed posts, replies included (#1456).
 */
final class PostCommentRepositoryTest extends DatabaseKernelTestCase
{
    public function testCountsTheCommentsOfEachRequestedPostWithTheirReplies(): void
    {
        $withReply = PostFactory::createOne();
        $root = PostCommentFactory::createOne(['post' => $withReply]);
        PostCommentFactory::createOne(['post' => $withReply, 'parent' => $root]);
        $withOne = PostFactory::createOne();
        PostCommentFactory::createOne(['post' => $withOne]);
        $notRequested = PostFactory::createOne();
        PostCommentFactory::createOne(['post' => $notRequested]);

        $counts = $this->repository()->countByPostIds([(int) $withReply->getId(), (int) $withOne->getId()]);

        self::assertEquals([(int) $withReply->getId() => 2, (int) $withOne->getId() => 1], $counts);
    }

    public function testAPostWithoutCommentsIsMissingFromTheCounts(): void
    {
        $post = PostFactory::createOne();

        self::assertSame([], $this->repository()->countByPostIds([(int) $post->getId()]));
    }

    public function testNoPostsGiveNoCounts(): void
    {
        self::assertSame([], $this->repository()->countByPostIds([]));
    }

    private function repository(): PostCommentRepository
    {
        return self::getContainer()->get(PostCommentRepository::class);
    }
}
