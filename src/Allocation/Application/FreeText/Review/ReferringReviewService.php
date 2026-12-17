<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Review;

use App\Allocation\Application\Contracts\ReferringLinkStoreInterface;
use App\Allocation\Application\FreeText\Referring\ReferringLinkReresolver;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Decisions of the referring hospital review (ADR 054, section 7). Every decision is stored on the term and then
 * applied to all its links at once: they are resolved again, or deleted when the term is rejected.
 */
final readonly class ReferringReviewService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ReferringLinkReresolver $reresolver,
        private ReferringLinkStoreInterface $links,
    ) {
    }

    public function assignHospital(ReferringTerm $term, Hospital $hospital): void
    {
        $term->assignHospital($hospital);
        $this->resolveAgain($term);
    }

    public function markAsPlace(ReferringTerm $term, string $place): void
    {
        $term->markAsPlace($place);
        $this->resolveAgain($term);
    }

    /** The links are deleted; the term row stays, so that it is not proposed again. */
    public function reject(ReferringTerm $term): void
    {
        $term->reject();
        $this->em->flush();
        $this->links->deleteLinksOfTerm($this->idOf($term));
    }

    /**
     * Sends a decided term back to the open list (administrators; ReferringReviewAttribute::CORRECT). Links of a term
     * that was rejected come back only with the next extraction of their allocations.
     */
    public function reopen(ReferringTerm $term): void
    {
        $term->reopen();
        $this->resolveAgain($term);
    }

    private function resolveAgain(ReferringTerm $term): void
    {
        $this->em->flush();
        $this->reresolver->run(ReferringLinkReresolver::BATCH_SIZE, $this->idOf($term));
    }

    private function idOf(ReferringTerm $term): int
    {
        return $term->getId() ?? throw new \LogicException('The term must be stored before it is decided.');
    }
}
