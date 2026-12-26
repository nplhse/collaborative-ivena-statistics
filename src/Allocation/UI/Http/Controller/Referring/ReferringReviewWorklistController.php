<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Referring;

use App\Allocation\Application\Contracts\ReferringReviewReaderInterface;
use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Allocation\Domain\Enum\ReferringReviewSegment;
use App\Allocation\UI\Http\Controller\Review\FreeTextReviewScope;
use App\Allocation\UI\Http\DTO\ReferringReviewWorklistQueryDTO;
use App\Shared\UI\Http\Query\MapFilterQuery;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Worklist of the referring hospital review (ADR 054, section 7).
 */
#[IsGranted(ReferringReviewAttribute::VIEW)]
final class ReferringReviewWorklistController extends AbstractController
{
    public function __construct(
        private readonly ReferringReviewReaderInterface $query,
        private readonly FreeTextReviewScope $scope,
        private readonly TranslatorInterface $translator,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    #[Route('/tools/referring-review', name: 'app_tools_referring_review', methods: ['GET'])]
    public function __invoke(
        #[CurrentUser] User $user,
        #[MapFilterQuery] ReferringReviewWorklistQueryDTO $query = new ReferringReviewWorklistQueryDTO(),
    ): Response {
        $hospitalIds = $this->scope->hospitalIds($user);
        // Rejected terms have no allocations any more; only administrators see that tab.
        $segment = null !== $hospitalIds && ReferringReviewSegment::Rejected === $query->segment ? ReferringReviewSegment::Open : $query->segment;
        $paginator = $this->paginator
            ->query($this->query->worklist($segment, $query->search, $query->sortBy, $query->orderBy, $hospitalIds))
            ->perPage(max(1, $query->limit))
            ->paginate($query->page);

        $counts = $this->query->counts($hospitalIds);
        $listQueryParams = array_filter([
            'search' => $query->search,
            'sortBy' => 'allocations' !== $query->sortBy ? $query->sortBy : null,
            'orderBy' => 'desc' !== $query->orderBy ? $query->orderBy : null,
        ], static fn (?string $value): bool => null !== $value && '' !== $value);

        $segmentTabs = [];
        foreach (ReferringReviewSegment::cases() as $tab) {
            if (null !== $hospitalIds && ReferringReviewSegment::Rejected === $tab) {
                continue;
            }
            $segmentTabs[] = [
                'name' => \sprintf(
                    '%s (%d)',
                    $this->translator->trans('referring.review.segment.'.$tab->value, [], 'allocation'),
                    $counts[$tab->value] ?? 0,
                ),
                'path' => $this->generateUrl('app_tools_referring_review', [...$listQueryParams, 'segment' => $tab->value]),
                'active' => $tab === $segment,
            ];
        }

        $open = $counts[ReferringReviewSegment::Open->value] ?? 0;
        $decided = ($counts[ReferringReviewSegment::Decided->value] ?? 0) + ($counts[ReferringReviewSegment::Rejected->value] ?? 0);

        return $this->render('@Allocation/referring/review_worklist.html.twig', [
            'paginator' => $paginator,
            'results' => $paginator->getItems(),
            'num_results' => $paginator->getTotalItems() ?? 0,
            'query' => $query,
            'segment' => $segment,
            'segment_tabs' => $segmentTabs,
            'progress' => ['decided' => $decided, 'total' => $decided + $open],
        ]);
    }
}
