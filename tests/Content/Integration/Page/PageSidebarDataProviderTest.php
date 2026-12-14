<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Page;

use App\Content\Application\Page\PageSidebarDataProvider;
use App\Content\Domain\Entity\Post;
use App\Content\Domain\Enum\PostStatus;
use App\Content\Infrastructure\Factory\PostFactory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class PageSidebarDataProviderTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testGetDataIncludesLatestPublishedPosts(): void
    {
        self::mockTime('2026-05-15 10:00:00');
        PostFactory::createOne([
            'title' => 'Sidebar Post',
            'slug' => 'sidebar-post',
            'status' => PostStatus::PUBLISHED,
            'publishedAt' => new \DateTimeImmutable('2026-05-15 09:00:00'),
        ]);

        $data = self::getContainer()->get(PageSidebarDataProvider::class)->getData();

        self::assertSame(['Sidebar Post'], array_map(static fn (Post $post): ?string => $post->getTitle(), $data['latest_posts']));
    }
}
