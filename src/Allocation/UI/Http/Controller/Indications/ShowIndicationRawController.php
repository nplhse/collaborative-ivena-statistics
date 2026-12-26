<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Indications;

use App\Allocation\Application\Contracts\IndicationRawOccurrenceReaderInterface;
use App\Allocation\Application\Indication\IndicationRawReviewActivities;
use App\Allocation\Application\Security\IndicationRawReviewAttribute;
use App\Allocation\Domain\Entity\IndicationRaw;
use App\User\Domain\Entity\User;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Read-only details of a raw indication (#3241). Decisions are made on the review page.
 */
#[IsGranted(IndicationRawReviewAttribute::VIEW)]
final class ShowIndicationRawController extends AbstractController
{
    public function __construct(
        private readonly IndicationRawOccurrenceReaderInterface $occurrences,
        private readonly IndicationRawReviewScope $scope,
    ) {
    }

    #[Route(
        '/tools/indication-review/{publicId}/details',
        name: 'app_tools_indication_review_show',
        requirements: ['publicId' => Requirement::UUID],
        methods: ['GET'],
    )]
    public function __invoke(
        #[MapEntity(expr: 'repository.findOneByPublicId(publicId)')] IndicationRaw $raw,
        #[CurrentUser] User $user,
        Request $request,
    ): Response {
        $id = (int) $raw->getId();
        $canEditMatch = $this->isGranted(IndicationRawReviewAttribute::EDIT_MATCH);

        return $this->render('@Allocation/indications/show_raw.html.twig', [
            'raw' => $raw,
            // Counts the allocations of all hospitals, so only reviewers and administrators see it (#3292).
            'occurrence_count' => $canEditMatch ? $this->occurrences->fetchOccurrenceCount($id) : null,
            'sample_allocations' => $this->occurrences->fetchSampleAllocations($id, $this->scope->sampleHospitalIds($user)),
            'activities' => IndicationRawReviewActivities::byOtherUsers($raw, null),
            'can_decide' => $canEditMatch || $this->isGranted(IndicationRawReviewAttribute::REVIEW, $raw),
            // The review page continues with the next item of the worklist the user came from.
            'worklist_query' => array_filter([
                'segment' => $request->query->getString('segment'),
                'search' => $request->query->getString('search'),
            ]),
        ]);
    }
}
