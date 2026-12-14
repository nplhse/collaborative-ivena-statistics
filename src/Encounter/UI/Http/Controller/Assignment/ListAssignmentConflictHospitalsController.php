<?php

declare(strict_types=1);

namespace App\Encounter\UI\Http\Controller\Assignment;

use App\Encounter\Application\Contract\AssignmentConflictReaderInterface;
use App\Encounter\Application\Contract\EncounterAccessGrantRepositoryInterface;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\UI\Navigation\AssignmentConflictToolProvider;
use App\Encounter\UI\Twig\AssignmentPoolColumns;
use App\Shared\Application\Navigation\Tool\ToolRegistry;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use App\Shared\UI\Twig\DataTable\DataTableArrayRows;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Entry of the assignment conflicts (ADR 037): the data pool as a table, one row per hospital the user may
 * review (grant action REVIEW, or every hospital with open conflicts for administrators, who hold REVIEW
 * implicitly, ADR 028), with its open conflicts, deferred records and newest open conflict (#1402), next to the
 * overall status and the related encounter tools. The table also shows a single hospital; its name opens the
 * hospital's conflict list.
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ListAssignmentConflictHospitalsController extends AbstractController
{
    /** Page sizes of the DataTable footer. */
    private const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        private readonly EncounterAccessGrantRepositoryInterface $grantRepository,
        private readonly AssignmentConflictReaderInterface $conflicts,
        private readonly PaginatorInterface $paginator,
        private readonly ToolRegistry $tools,
    ) {
    }

    #[Route('/tools/encounter-assignments', name: 'app_tools_encounter_assignments', methods: ['GET'])]
    public function __invoke(#[CurrentUser] User $user, Request $request): Response
    {
        $hospitals = [];
        foreach ($this->grantRepository->findForUser($user) as $grant) {
            if ($grant->allows(EncounterGrantAction::Review)) {
                $hospitals[(int) $grant->getHospital()->getId()] = (string) $grant->getHospital()->getName();
            }
        }

        if ($this->isGranted('ROLE_ADMIN')) {
            foreach ($this->conflicts->hospitalsWithConflicts() as $hospital) {
                $hospitals[$hospital['id']] = $hospital['name'];
            }
        }

        $pool = $this->conflicts->poolOf(array_keys($hospitals));
        $rows = [];
        foreach ($hospitals as $id => $name) {
            $rows[] = [
                'id' => $id,
                'name' => $name,
                'open' => $pool[$id]['open'] ?? 0,
                'deferred' => $pool[$id]['deferred'] ?? 0,
                'newest_open' => $pool[$id]['newest_open'] ?? null,
            ];
        }

        $search = $request->query->getString('search');
        $sortBy = $request->query->getString('sortBy', AssignmentPoolColumns::DEFAULT_SORT_BY);
        $orderBy = 'desc' === $request->query->getString('orderBy') ? 'desc' : 'asc';
        $rows = DataTableArrayRows::apply($rows, $search, $sortBy, $orderBy, AssignmentPoolColumns::SORT_KEYS, AssignmentPoolColumns::DEFAULT_SORT_BY);
        $limit = \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0];

        return $this->render('@Encounter/assignment/index.html.twig', [
            'paginator' => $this->paginator->query($rows)->perPage(max(1, $limit))->paginate(max(1, $request->query->getInt('page', 1))),
            'columns' => AssignmentPoolColumns::columns(),
            'search' => $search,
            'sortBy' => \in_array($sortBy, AssignmentPoolColumns::SORT_KEYS, true) ? $sortBy : AssignmentPoolColumns::DEFAULT_SORT_BY,
            'orderBy' => $orderBy,
            'totals' => [
                'open' => array_sum(array_column($rows, 'open')),
                'deferred' => array_sum(array_column($rows, 'deferred')),
            ],
            'relatedTools' => $this->tools->relatedTools(AssignmentConflictToolProvider::ASSIGNMENTS, ToolTopic::Encounters),
        ]);
    }
}
