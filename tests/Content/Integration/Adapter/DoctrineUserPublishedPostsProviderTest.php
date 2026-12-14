<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Adapter;

use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Adapter\DoctrineUserPublishedPostsProvider;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class DoctrineUserPublishedPostsProviderTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    public function testCountPublishedExcludesDraftsAndFuturePosts(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        $user = UserFactory::createOne();
        $userId = $user->getId();
        self::assertNotNull($userId);

        PostFactory::createOne([
            'createdBy' => $user,
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-14 10:00:00'),
        ]);
        PostFactory::createOne([
            'createdBy' => $user,
            'status' => PostStatus::DRAFT,
            'publishedAt' => null,
        ]);
        PostFactory::createOne([
            'createdBy' => $user,
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-17 10:00:00'),
        ]);

        $provider = self::getContainer()->get(DoctrineUserPublishedPostsProvider::class);

        self::assertSame(1, $provider->countPublishedByUserId($userId));
    }
}
