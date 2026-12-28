<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Validation;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Encounter\Domain\Entity\Encounter;
use Cois\Plugin\EdVisit\Application\Contract\MatchValidationReaderInterface;
use Cois\Plugin\EdVisit\Application\Validation\ScoreBands;
use Cois\Plugin\EdVisit\Application\Validation\ValidationReport;
use Cois\Plugin\EdVisit\Domain\Entity\MatchValidationItem;
use Cois\Plugin\EdVisit\Domain\Enum\ValidationVerdict;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * One validation sample (#1057): its report per stratum and score band, weighted by the population when
 * it was drawn, and its items with their verdicts.
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ShowValidationSampleController extends AbstractController
{
    /** Page sizes of the case list (DataTable footer, #1402). */
    private const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        private readonly MatchValidationReaderInterface $validation,
        private readonly PaginatorInterface $paginator,
    ) {
    }

    #[Route('/tools/encounter-review/{id}/validation/{sampleId}', name: 'app_tools_encounter_validation_sample', requirements: ['id' => '\d+', 'sampleId' => '\d+'], methods: ['GET'])]
    public function __invoke(Request $request, Hospital $hospital, int $sampleId): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, EdVisitBundle::pluginKey()));

        $sample = $this->validation->sample((int) $hospital->getId(), $sampleId) ?? throw $this->createNotFoundException('Sample not found in this hospital.');
        $items = $this->validation->items($sample);
        $report = ValidationReport::build(
            new ScoreBands($sample->getScoreBands()),
            array_map(static fn (MatchValidationItem $item): array => ['stratum' => $item->getStratum(), 'band' => $item->getBand(), 'verdict' => $item->getVerdict(), 'replaced' => $item->getReplacementEncounter() instanceof Encounter], $items),
            $sample->getPopulation(),
        );
        $next = array_find($items, static fn (MatchValidationItem $item): bool => !$item->getVerdict() instanceof ValidationVerdict);

        return $this->render('@EdVisit/validation/sample.html.twig', [
            'hospital' => $hospital,
            'sample' => $sample,
            'items' => $this->paginator->query($items)
                ->perPage(max(1, \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0]))
                ->paginate(max(1, $request->query->getInt('page', 1))),
            'item_count' => \count($items),
            'judged_count' => \count(array_filter($items, static fn (MatchValidationItem $item): bool => $item->getVerdict() instanceof ValidationVerdict)),
            'report' => $report,
            'next' => $next,
        ]);
    }
}
