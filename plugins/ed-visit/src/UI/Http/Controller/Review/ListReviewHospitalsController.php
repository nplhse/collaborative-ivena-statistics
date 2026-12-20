<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Review;

use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Shared\Application\Navigation\Tool\ToolRegistry;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use App\Shared\UI\Twig\DataTable\DataTableArrayRows;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Contract\MatchReviewReaderInterface;
use Cois\Plugin\EdVisit\Application\Contract\ValidationPoolReaderInterface;
use Cois\Plugin\EdVisit\Application\Review\ReviewPool;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Cois\Plugin\EdVisit\UI\Navigation\EncounterToolProvider;
use Cois\Plugin\EdVisit\UI\Review\ReviewPoolColumns;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Entry of the match review (#1054) and of the validation (#1128 Tools card): the data pool as a table, one row
 * per hospital the user may review (#1402). The review shows each hospital's allocations and ED visits in the
 * month of its latest visit; `?mode=validation` shows its validation samples instead and links each hospital to
 * them. The table also shows a single hospital. Administrators see every hospital with encounter data (they hold
 * REVIEW implicitly, ADR 028).
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ListReviewHospitalsController extends AbstractController
{
    public const string ROUTE = 'app_tools_encounter_review';

    public const string MODE_VALIDATION = 'validation';

    /** Page sizes of the DataTable footer. */
    private const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        private readonly EncounterAccessGrantRepositoryInterface $grantRepository,
        private readonly MatchReviewReaderInterface $review,
        private readonly ReviewPool $reviewPool,
        private readonly ValidationPoolReaderInterface $validationPool,
        private readonly PaginatorInterface $paginator,
        private readonly ToolRegistry $tools,
    ) {
    }

    #[Route('/tools/encounter-review', name: self::ROUTE, methods: ['GET'])]
    public function __invoke(#[CurrentUser] User $user, Request $request): Response
    {
        $validation = self::MODE_VALIDATION === $request->query->getString('mode');

        $hospitals = [];
        foreach ($this->grantRepository->findForUser($user) as $grant) {
            if ($grant->appliesTo(EdVisitBundle::pluginKey()) && $grant->allows(EncounterGrantAction::Review)) {
                $hospitals[(int) $grant->getHospital()->getId()] = (string) $grant->getHospital()->getName();
            }
        }

        if ($this->isGranted('ROLE_ADMIN')) {
            foreach ($this->review->hospitalsWithEncounters() as $hospital) {
                $hospitals[$hospital['id']] = $hospital['name'];
            }
        }

        $rows = $validation ? $this->validationRows($hospitals) : $this->reviewPool->rows($hospitals);
        $current = $validation ? EncounterToolProvider::VALIDATION : EncounterToolProvider::REVIEW;
        $sortKeys = $validation ? ReviewPoolColumns::VALIDATION_SORT_KEYS : ReviewPoolColumns::REVIEW_SORT_KEYS;

        $search = $request->query->getString('search');
        $sortBy = $request->query->getString('sortBy', ReviewPoolColumns::DEFAULT_SORT_BY);
        $sortBy = \in_array($sortBy, $sortKeys, true) ? $sortBy : ReviewPoolColumns::DEFAULT_SORT_BY;
        $orderBy = 'desc' === $request->query->getString('orderBy') ? 'desc' : 'asc';
        $rows = DataTableArrayRows::apply($rows, $search, $sortBy, $orderBy, $sortKeys, ReviewPoolColumns::DEFAULT_SORT_BY);
        $limit = \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0];

        return $this->render('@EdVisit/review/index.html.twig', [
            'validation' => $validation,
            'paginator' => $this->paginator->query($rows)->perPage(max(1, $limit))->paginate(max(1, $request->query->getInt('page', 1))),
            'columns' => $validation ? ReviewPoolColumns::validation() : ReviewPoolColumns::review(),
            'search' => $search,
            'sortBy' => $sortBy,
            'orderBy' => $orderBy,
            'totals' => $this->totals($rows, $validation ? ['items', 'judged', 'open'] : ['allocations', 'automatic', 'linked', 'proposed', 'no_proposal']),
            'relatedTools' => $this->tools->relatedTools($current, ToolTopic::Encounters),
        ]);
    }

    /**
     * Sums of the given counts over the rows of the table (after the search, on all pages), for the status card.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $keys
     *
     * @return array<string, int>
     */
    private function totals(array $rows, array $keys): array
    {
        $totals = [];
        foreach ($keys as $key) {
            $totals[$key] = (int) array_sum(array_column($rows, $key));
        }

        return $totals;
    }

    /**
     * @param array<int, string> $hospitals name by id
     *
     * @return list<array{id: int, name: string, samples: int, items: int, judged: int, open: int, judged_share: ?float, latest_sample: ?\DateTimeImmutable}>
     */
    private function validationRows(array $hospitals): array
    {
        $pool = $this->validationPool->poolOf(array_keys($hospitals));
        $rows = [];
        foreach ($hospitals as $id => $name) {
            $counts = $pool[$id] ?? null;
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'samples' => $counts['samples'] ?? 0,
                'items' => $counts['items'] ?? 0,
                'judged' => $counts['judged'] ?? 0,
                'open' => null === $counts ? 0 : $counts['items'] - $counts['judged'],
                'judged_share' => null === $counts || 0 === $counts['items'] ? null : $counts['judged'] / $counts['items'],
                'latest_sample' => $counts['latest_sample'] ?? null,
            ];
        }

        return $rows;
    }
}
