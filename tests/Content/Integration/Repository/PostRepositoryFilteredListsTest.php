<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Repository;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Entity\PostTag;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostCategoryFactory;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Factory\PostTagFactory;
use App\Content\Infrastructure\Repository\PostRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Pagination\PaginatesQueries;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * The category and tag pages of the blog. Now is 2026-05-15 10:00. Every listed post has two tags, so the tag join
 * returns two rows per post.
 */
final class PostRepositoryFilteredListsTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;
    use PaginatesQueries;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $news = PostCategoryFactory::createOne(['name' => 'News', 'slug' => 'news']);
        $dev = PostCategoryFactory::createOne(['name' => 'Dev', 'slug' => 'dev']);
        $php = PostTagFactory::createOne(['name' => 'PHP', 'slug' => 'php']);
        $release = PostTagFactory::createOne(['name' => 'Release', 'slug' => 'release']);
        $symfony = PostTagFactory::createOne(['name' => 'Symfony', 'slug' => 'symfony']);

        $this->post('Newest', '2026-05-15 09:00:00', $news, [$php, $release]);
        $this->post('Middle', '2026-05-15 08:00:00', $news, [$php, $release]);
        $this->post('Oldest', '2026-05-15 07:00:00', $news, [$php, $release]);
        $this->post('Draft', '2026-05-15 06:00:00', $news, [$php, $release], PostStatus::DRAFT);
        $this->post('Scheduled', '2026-05-15 10:00:01', $news, [$php, $release]);
        $this->post('Other category and tag', '2026-05-15 05:00:00', $dev, [$symfony, $release]);

        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    public function testTheCategoryListShowsItsPublishedPostsThatAreDue(): void
    {
        /** @var list<Post> $posts */
        $posts = $this->repository()->publishedByCategoryQuery('news')->getQuery()->getResult();

        self::assertSame(['Newest', 'Middle', 'Oldest'], $this->titles($posts));
    }

    public function testTheTagListShowsItsPublishedPostsThatAreDue(): void
    {
        /** @var list<Post> $posts */
        $posts = $this->repository()->publishedByTagQuery('php')->getQuery()->getResult();

        self::assertSame(['Newest', 'Middle', 'Oldest'], $this->titles($posts));
    }

    public function testATagPageCountsEachPostOnce(): void
    {
        $page = $this->paginateQuery($this->repository()->publishedByTagQuery('php'), 2);

        self::assertSame([3, ['Newest', 'Middle']], [$page->getTotalItems(), $this->titles($page->getItems())]);
    }

    public function testATagPageLoadsAllTagsOfAPostNotOnlyTheFilteredOne(): void
    {
        $page = $this->paginateQuery($this->repository()->publishedByTagQuery('php'), 2);

        $post = $page->getItems()[0];
        self::assertInstanceOf(Post::class, $post);
        self::assertEqualsCanonicalizing(['PHP', 'Release'], $post->getTags()->map(static fn (PostTag $tag): string => (string) $tag->getName())->getValues());
    }

    /**
     * @param list<PostTag> $tags
     */
    private function post(string $title, string $publishedAt, object $category, array $tags, PostStatus $status = PostStatus::PUBLISHED): void
    {
        PostFactory::createOne([
            'title' => $title,
            'status' => $status,
            'publishedAt' => new \DateTimeImmutable($publishedAt),
            'category' => $category,
            'tags' => $tags,
        ]);
    }

    private function repository(): PostRepository
    {
        return self::getContainer()->get(PostRepository::class);
    }

    /**
     * @param array<mixed> $posts
     *
     * @return list<string>
     */
    private function titles(array $posts): array
    {
        return array_values(array_map(static fn (mixed $post): string => $post instanceof Post ? (string) $post->getTitle() : '', $posts));
    }
}
