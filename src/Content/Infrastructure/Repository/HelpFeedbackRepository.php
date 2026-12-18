<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Repository;

use App\Content\Application\Contract\HelpFeedbackLookupInterface;
use App\Content\Domain\Entity\HelpFeedback;
use App\Content\Domain\Entity\Page;
use App\User\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * @extends ServiceEntityRepository<HelpFeedback>
 */
#[AsAlias(HelpFeedbackLookupInterface::class)]
final class HelpFeedbackRepository extends ServiceEntityRepository implements HelpFeedbackLookupInterface
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HelpFeedback::class);
    }

    #[\Override]
    public function findByUserAndPage(User $user, Page $page): ?HelpFeedback
    {
        return $this->findOneBy(['user' => $user, 'page' => $page]);
    }
}
