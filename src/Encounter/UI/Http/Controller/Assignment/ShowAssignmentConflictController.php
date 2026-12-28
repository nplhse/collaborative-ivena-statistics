<?php

declare(strict_types=1);

namespace App\Encounter\UI\Http\Controller\Assignment;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Assignment\AssignmentCandidateDetail;
use App\Encounter\Application\Assignment\AssignmentConflictDetail;
use App\Encounter\Application\Assignment\AssignmentReviewScope;
use App\Encounter\Application\Contract\AssignmentConflictReaderInterface;
use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Display\EncounterListColumnRegistry;
use App\Encounter\Application\Display\PendingRecordDetailsRegistry;
use App\Encounter\Application\Display\RecordSectionRegistry;
use App\Encounter\Application\Security\EncounterAttribute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * One open assignment conflict (#1402): the record and what its import asked for on the left, compared with the
 * candidate chosen on the right; the decision in the bar below. "Assign" and "defer" post to the decide route,
 * which continues with the next open conflict; "skip" opens it without deciding.
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ShowAssignmentConflictController extends AbstractController
{
    public function __construct(
        private readonly AssignmentConflictReaderInterface $conflicts,
        private readonly AssignmentReviewScope $reviewScope,
        private readonly EncounterDimensionRegistry $dimensions,
        private readonly PendingRecordDetailsRegistry $details,
        private readonly RecordSectionRegistry $sections,
        private readonly EncounterListColumnRegistry $columns,
    ) {
    }

    #[Route('/tools/encounter-assignments/{id}/conflicts/{pendingId}', name: 'app_tools_encounter_assignments_conflict', requirements: ['id' => '\d+', 'pendingId' => '\d+'], methods: ['GET'])]
    public function __invoke(Hospital $hospital, int $pendingId): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, $hospital);
        $hospitalId = (int) $hospital->getId();
        $schemas = $this->reviewScope->schemasFor($hospital);

        $conflict = $this->conflicts->conflict($hospitalId, $pendingId, $schemas);
        if (!$conflict instanceof AssignmentConflictDetail) {
            $this->addFlash('warning', new TranslatableMessage('encounter.assignment.flash.not_open', domain: 'encounter'));

            return $this->redirectToRoute('app_tools_encounter_assignments_hospital', ['id' => $hospitalId]);
        }

        $next = $this->conflicts->nextOpenAfter($hospitalId, $pendingId, $schemas);
        $existing = array_values(array_map(
            static fn (AssignmentCandidateDetail $candidate): int => $candidate->encounterId,
            array_filter($conflict->candidates, static fn (AssignmentCandidateDetail $candidate): bool => $candidate->exists()),
        ));
        $sections = [];
        foreach ($existing as $encounterId) {
            $sections[$encounterId] = $this->sections->forEncounter($encounterId, $hospital);
        }

        return $this->render('@Encounter/assignment/conflict.html.twig', [
            'hospital' => $hospital,
            'conflict' => $conflict,
            'schema_label' => $this->dimensions->has($conflict->schema)
                ? $this->dimensions->get($conflict->schema)->label()
                : new TranslatableMessage('encounter.import.schema.unknown', ['schema' => $conflict->schema], 'encounter'),
            'record' => $this->details->detailsFor($conflict->schema, $conflict->recordId),
            'skip_url' => null === $next
                ? $this->generateUrl('app_tools_encounter_assignments_hospital', ['id' => $hospitalId])
                : $this->generateUrl('app_tools_encounter_assignments_conflict', ['id' => $hospitalId, 'pendingId' => $next]),
            'list_columns' => $this->columns->columns(),
            'cells' => $this->columns->cells($existing, array_keys($this->columns->columns())),
            'sections' => $sections,
        ]);
    }
}
