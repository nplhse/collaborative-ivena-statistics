<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Indications;

use App\Allocation\Application\Explore\Catalog\CatalogMappingQualityWarningFactory;
use App\Allocation\Domain\Enum\IndicationRawReviewWorklistSegment;
use App\Allocation\Infrastructure\Query\IndicationRawOccurrenceQuery;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Allocation\Infrastructure\Security\Voter\IndicationRawReviewVoter;
use App\Allocation\UI\Http\DTO\IndicationRawReviewWorklistQueryDTO;
use App\Shared\UI\Http\Query\MapFilterQuery;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginatorInterface;

#[IsGranted(IndicationRawReviewVoter::VIEW)]
final class IndicationRawReviewWorklistController extends AbstractController
{
    public function __construct(
        private readonly IndicationRawRepository $rawRepository,
        private readonly IndicationRawOccurrenceQuery $occurrenceQuery,
        private readonly CatalogMappingQualityWarningFactory $mappingQualityWarningFactory,
        private readonly TranslatorInterface $translator,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    #[Route('/tools/indication-review', name: 'app_tools_indication_review', methods: ['GET'])]
    public function __invoke(
        #[MapFilterQuery] IndicationRawReviewWorklistQueryDTO $query,
    ): Response {
        $query = $this->normalizeQuery($query);
        $canEditMatch = $this->isGranted(IndicationRawReviewVoter::EDIT_MATCH);
        // The occurrences count the allocations of all hospitals, so only reviewers and administrators see them (#3292).
        if (!$canEditMatch) {
            $query = $query->withoutOccurrenceSort();
        }
        $paginator = $this->paginator
            ->query($this->rawRepository->reviewWorklistQuery($query))
            ->perPage($query->limit > 0 ? $query->limit : 1)
            ->paginate($query->page);
        $results = $paginator->getItems();
        $numResults = $paginator->getTotalItems() ?? 0;

        $rawIds = array_map(static fn (object $raw): int => (int) $raw->getId(), $results);
        $occurrenceCounts = $canEditMatch ? $this->occurrenceQuery->fetchCountsForIds($rawIds) : [];

        $listQueryParams = $this->listQueryParams($query);

        $segmentTabs = [];
        foreach (IndicationRawReviewWorklistSegment::tabOrder() as $segment) {
            $segmentTabs[] = [
                'name' => sprintf(
                    '%s (%d)',
                    $this->translator->trans('indication.review.segment.'.$segment->value, [], 'allocation'),
                    $this->occurrenceQuery->countBySegment($segment->value),
                ),
                'path' => $this->generateUrl('app_tools_indication_review', [
                    ...$listQueryParams,
                    'segment' => $segment->value,
                ]),
                'active' => $segment === $query->segment,
            ];
        }

        return $this->render('@Allocation/indications/review_worklist.html.twig', [
            'paginator' => $paginator,
            'results' => $results,
            'num_results' => $numResults,
            'occurrence_counts' => $occurrenceCounts,
            'query' => $query,
            'segment_tabs' => $segmentTabs,
            'progress' => $this->occurrenceQuery->reviewProgress(),
            'can_edit_match' => $canEditMatch,
            'can_review' => $this->isGranted(IndicationRawReviewVoter::REVIEW),
            'qualityWarnings' => $canEditMatch ? $this->mappingQualityWarningFactory->create() : [],
        ]);
    }

    private function normalizeQuery(IndicationRawReviewWorklistQueryDTO $query): IndicationRawReviewWorklistQueryDTO
    {
        $segment = $query->segment->forWorklist();
        if ($segment === $query->segment) {
            return $query;
        }

        return new IndicationRawReviewWorklistQueryDTO(
            page: $query->page,
            limit: $query->limit,
            orderBy: $query->orderBy,
            sortBy: $query->sortBy,
            search: $query->search,
            segment: $segment,
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    private function listQueryParams(IndicationRawReviewWorklistQueryDTO $query): array
    {
        return array_filter([
            'search' => $query->search,
            'sortBy' => 'createdAt' !== $query->sortBy ? $query->sortBy : null,
            'orderBy' => 'asc' !== $query->orderBy ? $query->orderBy : null,
        ], static fn (mixed $value): bool => null !== $value && '' !== $value);
    }
}
