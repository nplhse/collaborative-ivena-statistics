<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Referring;

use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use App\Allocation\UI\Http\Controller\Review\FreeTextReviewScope;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Read-only details of a referring term (#3241). Decisions are made on the review page.
 */
#[IsGranted(ReferringReviewAttribute::VIEW)]
final class ShowReferringTermController extends AbstractController
{
    public function __construct(
        private readonly ReferringReviewReaderInterface $query,
        private readonly FreeTextReviewScope $scope,
    ) {
    }

    #[Route('/tools/referring-review/{id}/details', name: 'app_tools_referring_review_show', requirements: ['id' => Requirement::DIGITS], methods: ['GET'])]
    public function __invoke(ReferringTerm $term, #[CurrentUser] User $user, Request $request): Response
    {
        $hospitalIds = $this->scope->hospitalIds($user);
        $termId = (int) $term->getId();
        $allocations = $this->query->allocations($termId, $hospitalIds);
        // The same rule as on the review page: owners only see terms of their own allocations.
        if (0 === $allocations && null !== $hospitalIds) {
            throw $this->createNotFoundException();
        }

        $editAttribute = $term->getDecision() instanceof ReferringTermDecision ? ReferringReviewAttribute::CORRECT : ReferringReviewAttribute::DECIDE;

        return $this->render('@Allocation/referring/show_term.html.twig', [
            'term' => $term,
            'allocations' => $allocations,
            'resolutions' => $this->query->resolutions($termId, $hospitalIds),
            'receiving_hospitals' => $this->query->receivingHospitals($termId, $hospitalIds),
            'sample_allocations' => $this->query->sampleAllocations($termId, $hospitalIds),
            'can_decide' => $this->isGranted($editAttribute, $term),
            'worklist_query' => array_filter(['search' => $request->query->getString('search')]),
        ]);
    }
}
