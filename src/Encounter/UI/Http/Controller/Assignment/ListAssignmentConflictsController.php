<?php

declare(strict_types=1);

namespace App\Encounter\UI\Http\Controller\Assignment;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Assignment\AssignmentReviewScope;
use App\Encounter\Application\Contract\AssignmentConflictReaderInterface;
use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\UI\Twig\AssignmentConflictColumns;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Open assignment conflicts of a hospital (ADR 037, #1274): records of attaching schemas whose case
 * pseudonym matches several encounters or contradicts their allocation link, with the candidates and the two
 * decisions (#1307, DecideAssignmentConflictController). A second tab lists, read only, the records left
 * unassigned for now with reviewer and time. Both are DataTables like the other review lists (#1402); each shows
 * the newest 200 records.
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ListAssignmentConflictsController extends AbstractController
{
    private const int LIST_LIMIT = 200;

    /** Page sizes of the DataTable footer. */
    private const array PAGE_SIZES = [25, 50, 100];

    public const string SEGMENT_OPEN = 'open';

    public const string SEGMENT_DEFERRED = 'deferred';

    public function __construct(
        private readonly AssignmentConflictReaderInterface $conflicts,
        private readonly AssignmentReviewScope $reviewScope,
        private readonly EncounterDimensionRegistry $dimensions,
        private readonly PaginatorInterface $paginator,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/tools/encounter-assignments/{id}', name: 'app_tools_encounter_assignments_hospital', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(Request $request, Hospital $hospital): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, $hospital);

        $hospitalId = (int) $hospital->getId();
        $schemas = $this->reviewScope->schemasFor($hospital);
        $segment = self::SEGMENT_DEFERRED === $request->query->getString('segment') ? self::SEGMENT_DEFERRED : self::SEGMENT_OPEN;
        $total = $this->conflicts->countOf($hospitalId, $schemas);
        $deferredTotal = $this->conflicts->countDeferredOf($hospitalId, $schemas);
        $records = self::SEGMENT_OPEN === $segment
            ? $this->conflicts->conflictsOf($hospitalId, self::LIST_LIMIT, $schemas)
            : $this->conflicts->deferredOf($hospitalId, self::LIST_LIMIT, $schemas);
        $labels = [];
        foreach ($records as $record) {
            $labels[$record->schema] ??= $this->schemaLabel($record->schema);
        }

        $tabs = [];
        foreach ([self::SEGMENT_OPEN => ['encounter.assignment.tab.open', $total], self::SEGMENT_DEFERRED => ['encounter.assignment.deferred.title', $deferredTotal]] as $key => [$label, $count]) {
            $tabs[] = [
                'name' => $this->translator->trans($label, ['count' => $count], 'encounter'),
                'path' => $this->generateUrl('app_tools_encounter_assignments_hospital', ['id' => $hospitalId] + (self::SEGMENT_OPEN === $key ? [] : ['segment' => $key])),
                'active' => $key === $segment,
            ];
        }

        $limit = \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0];

        return $this->render('@Encounter/assignment/conflicts.html.twig', [
            'hospital' => $hospital,
            'segment' => $segment,
            'tabs' => $tabs,
            'columns' => self::SEGMENT_OPEN === $segment ? AssignmentConflictColumns::open() : AssignmentConflictColumns::deferred(),
            'paginator' => $this->paginator->query($records)->perPage(max(1, $limit))->paginate(max(1, $request->query->getInt('page', 1))),
            'shown' => \count($records),
            'total' => self::SEGMENT_OPEN === $segment ? $total : $deferredTotal,
            'schema_labels' => $labels,
            'progress' => $this->conflicts->progressOf($hospitalId, $schemas),
        ]);
    }

    private function schemaLabel(string $schema): TranslatableInterface
    {
        return $this->dimensions->has($schema)
            ? $this->dimensions->get($schema)->label()
            : new TranslatableMessage('encounter.import.schema.unknown', ['schema' => $schema], 'encounter');
    }
}
