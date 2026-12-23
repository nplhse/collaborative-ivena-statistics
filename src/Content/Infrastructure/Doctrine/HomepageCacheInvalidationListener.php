<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Doctrine;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\UnitOfWork;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Clears the cached homepage (#433) after a page was saved, so the change is visible at once. Every page counts, not
 * only the homepage, because blocks can link to other pages and show their titles. Drafts are not public and do not
 * count.
 */
#[AsDoctrineListener(event: Events::onFlush, connection: 'default')]
#[AsDoctrineListener(event: Events::postFlush, connection: 'default')]
final class HomepageCacheInvalidationListener
{
    /** Fields of a translation that change with an autosaved draft. */
    private const array DRAFT_FIELDS = ['draftContent', 'draftRevision', 'draftUpdatedAt', 'updatedAt'];

    private bool $pageChanged = false;

    public function __construct(
        #[Autowire(service: 'cache.content.homepage')]
        private readonly CacheItemPoolInterface $cache,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $this->pageChanged = $this->hasPublicPageChange($args->getObjectManager()->getUnitOfWork());
    }

    public function postFlush(): void
    {
        if ($this->pageChanged) {
            $this->pageChanged = false;
            $this->cache->clear();
        }
    }

    private function hasPublicPageChange(UnitOfWork $unitOfWork): bool
    {
        foreach ([...$unitOfWork->getScheduledEntityInsertions(), ...$unitOfWork->getScheduledEntityDeletions()] as $entity) {
            if ($entity instanceof Page || $entity instanceof PageTranslation) {
                return true;
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Page) {
                return true;
            }

            if ($entity instanceof PageTranslation && [] !== array_diff(array_keys($unitOfWork->getEntityChangeSet($entity)), self::DRAFT_FIELDS)) {
                return true;
            }
        }

        return false;
    }
}
