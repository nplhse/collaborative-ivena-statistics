<?php

declare(strict_types=1);

namespace App\Tests\Content\Integration\Blog;

use App\Content\Domain\Entity\Post;
use App\Content\Infrastructure\Factory\PostFactory;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Blog posts are part of the audit log.
 */
final class PostAuditTest extends DatabaseKernelTestCase
{
    public function testCreatingAPostWritesAnAuditEntry(): void
    {
        $post = PostFactory::createOne();

        $entries = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditEntry::class)->findBy(
            ['entityClass' => Post::class, 'entityId' => (string) $post->getId(), 'action' => 'create'],
        );

        self::assertCount(1, $entries);
    }
}
