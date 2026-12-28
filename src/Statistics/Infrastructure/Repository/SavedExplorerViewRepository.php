<?php

declare(strict_types=1);

namespace App\Statistics\Infrastructure\Repository;

use App\Statistics\Domain\Entity\SavedExplorerView;
use App\Statistics\GenericAnalysis\Domain\Enum\AnalysisViewVisibility;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<SavedExplorerView>
 */
final class SavedExplorerViewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, SavedExplorerView::class);
    }

    public function save(SavedExplorerView $view): void
    {
        $this->getEntityManager()->persist($view);
        $this->getEntityManager()->flush();
    }

    public function remove(SavedExplorerView $view): void
    {
        $this->getEntityManager()->remove($view);
        $this->getEntityManager()->flush();
    }

    public function findBySlug(string $slug): ?SavedExplorerView
    {
        $view = $this->findOneBy(['slug' => $slug]);

        return $view instanceof SavedExplorerView ? $view : null;
    }

    /**
     * @return list<SavedExplorerView>
     */
    public function findByCreatorOrdered(User $user): array
    {
        /** @var list<SavedExplorerView> $items */
        $items = $this->createQueryBuilder('v')
            ->leftJoin('v.createdBy', 'creator')->addSelect('creator')
            ->andWhere('v.isSystem = :isSystem')
            ->andWhere('IDENTITY(v.createdBy) = :userId')
            ->setParameter('isSystem', false)
            ->setParameter('userId', $user->getId(), Types::INTEGER)
            ->orderBy('v.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * @return list<SavedExplorerView>
     */
    public function findAllSystemViewsOrdered(): array
    {
        /** @var list<SavedExplorerView> $items */
        $items = $this->createQueryBuilder('v')
            ->andWhere('v.isSystem = :isSystem')
            ->setParameter('isSystem', true)
            ->orderBy('v.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * Public views of all users, also of deleted accounts.
     *
     * @return list<SavedExplorerView>
     */
    public function findPublicSavedByUsers(): array
    {
        /** @var list<SavedExplorerView> $items */
        $items = $this->createQueryBuilder('v')
            ->leftJoin('v.createdBy', 'creator')->addSelect('creator')
            ->andWhere('v.isSystem = :isSystem')
            ->andWhere('v.visibility = :visibility')
            ->setParameter('isSystem', false)
            ->setParameter('visibility', AnalysisViewVisibility::Public)
            ->orderBy('v.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $items;
    }

    /**
     * @return list<SavedExplorerView>
     */
    public function findPublicByOthers(User $user): array
    {
        /** @var list<SavedExplorerView> $items */
        $items = $this->createQueryBuilder('v')
            ->leftJoin('v.createdBy', 'creator')->addSelect('creator')
            ->andWhere('v.isSystem = :isSystem')
            ->andWhere('v.visibility = :visibility')
            ->andWhere('IDENTITY(v.createdBy) != :userId')
            ->setParameter('isSystem', false)
            ->setParameter('visibility', AnalysisViewVisibility::Public)
            ->setParameter('userId', $user->getId(), Types::INTEGER)
            ->orderBy('v.title', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $items;
    }
}
