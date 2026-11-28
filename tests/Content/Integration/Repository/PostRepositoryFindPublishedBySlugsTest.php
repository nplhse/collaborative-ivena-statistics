<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Repository;

use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Content\Infrastructure\Repository\PostRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class PostRepositoryFindPublishedBySlugsTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        PostFactory::createOne([
            'slug' => 'published-slug',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-14 10:00:00'),
        ]);
        PostFactory::createOne([
            'slug' => 'draft-slug',
            'status' => PostStatus::DRAFT,
            'publishedAt' => null,
        ]);
        PostFactory::createOne([
            'slug' => 'future-slug',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-17 10:00:00'),
        ]);
    }

    public function testFindPublishedBySlugsFiltersDraftFutureAndMissingPosts(): void
    {
        $repository = self::getContainer()->get(PostRepository::class);

        $found = $repository->findPublishedBySlugs(['published-slug', 'draft-slug', 'future-slug', 'missing-slug']);

        self::assertSame(['published-slug'], array_map(static fn (Post $post): ?string => $post->getSlug(), $found));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function emptyInputs(): iterable
    {
        yield 'no slugs' => [[]];
        yield 'an empty slug' => [['']];
    }

    /**
     * @param list<string> $slugs
     */
    #[DataProvider('emptyInputs')]
    public function testFindPublishedBySlugsReturnsNothingForEmptyInput(array $slugs): void
    {
        $repository = self::getContainer()->get(PostRepository::class);

        $found = $repository->findPublishedBySlugs($slugs);

        self::assertSame([], $found);
    }
}
