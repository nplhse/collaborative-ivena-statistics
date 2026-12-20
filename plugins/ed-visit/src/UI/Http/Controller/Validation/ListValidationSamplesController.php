<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Validation;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Shared\Application\Navigation\Tool\ToolRegistry;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use Cois\Plugin\EdVisit\Application\Contract\MatchValidationReaderInterface;
use Cois\Plugin\EdVisit\Application\Contract\ValidationPoolReaderInterface;
use Cois\Plugin\EdVisit\Application\Validation\PlausibilityValidationReport;
use Cois\Plugin\EdVisit\Application\Validation\ScoreBands;
use Cois\Plugin\EdVisit\Application\Validation\ValidationReport;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Cois\Plugin\EdVisit\UI\Navigation\EncounterToolProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Match validation of one hospital (#1057): its samples (a new one is drawn on its own page, #1402), and the verdicts of all
 * samples per score band, separated by matcher version, and the pair verdicts by plausibility snapshot (#1156).
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ListValidationSamplesController extends AbstractController
{
    /** Page sizes of the sample list (DataTable footer, #1402). */
    private const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        private readonly MatchValidationReaderInterface $validation,
        private readonly ScoreBands $bands,
        private readonly PaginatorInterface $paginator,
        private readonly ValidationPoolReaderInterface $pool,
        private readonly ToolRegistry $tools,
    ) {
    }

    #[Route('/tools/encounter-review/{id}/validation', name: 'app_tools_encounter_validation', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(Request $request, Hospital $hospital): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, EdVisitBundle::pluginKey()));
        $hospitalId = (int) $hospital->getId();

        $reports = [];
        foreach ($this->validation->itemsByMatcherVersion($hospitalId) as $version => $items) {
            $reports[$version] = ValidationReport::build($this->bands, $items, null);
        }

        // The same counts as the hospital's row in the data pool (#1402): cases of all samples, judged and open.
        $counts = $this->pool->poolOf([$hospitalId])[$hospitalId] ?? ['items' => 0, 'judged' => 0];

        return $this->render('@EdVisit/validation/index.html.twig', [
            'hospital' => $hospital,
            'status' => ['judged' => $counts['judged'], 'open' => $counts['items'] - $counts['judged']],
            'related_tools' => $this->tools->relatedTools(EncounterToolProvider::VALIDATION, ToolTopic::Encounters),
            'samples' => $this->paginator->query($this->validation->samples($hospitalId))
                ->perPage(max(1, \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0]))
                ->paginate(max(1, $request->query->getInt('page', 1))),
            'reports' => $reports,
            'plausibility_report' => PlausibilityValidationReport::build($this->validation->pairItemsByPlausibility($hospitalId)),
        ]);
    }
}
