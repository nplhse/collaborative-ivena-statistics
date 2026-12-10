<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Validation;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Contract\MatchValidationReaderInterface;
use Cois\Plugin\EdVisit\Application\Contract\MatchValidatorInterface;
use Cois\Plugin\EdVisit\Application\Review\ReviewPeriod;
use Cois\Plugin\EdVisit\Application\Validation\PlausibilityValidationReport;
use Cois\Plugin\EdVisit\Application\Validation\ScoreBands;
use Cois\Plugin\EdVisit\Application\Validation\ValidationReport;
use Cois\Plugin\EdVisit\UI\Form\ValidationSampleType;
use Cois\Plugin\EdVisit\UI\Review\ReviewContextResolver;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\Pagination\PaginatorInterface;

/**
 * Match validation of one hospital (#1057): its samples, a form to draw a new one, and the verdicts of all
 * samples per score band, separated by matcher version, and the pair verdicts by plausibility snapshot (#1156).
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class ListValidationSamplesController extends AbstractController
{
    /** Page sizes of the sample list (DataTable footer, #1402). */
    private const array PAGE_SIZES = [25, 50, 100];

    public function __construct(
        private readonly MatchValidationReaderInterface $validation,
        private readonly MatchValidatorInterface $validator,
        private readonly ReviewContextResolver $contexts,
        private readonly ScoreBands $bands,
        private readonly PaginatorInterface $paginator,
        #[Autowire(param: 'app.encounter.validation.sample_size')]
        private readonly int $defaultSampleSize,
    ) {
    }

    #[Route('/tools/encounter-review/{id}/validation', name: 'app_tools_encounter_validation', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(Request $request, Hospital $hospital, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, $hospital);
        $hospitalId = (int) $hospital->getId();

        $period = $this->contexts->period($request, $hospitalId);
        $form = $this->createForm(ValidationSampleType::class, [
            'from' => $period->from,
            'to' => $period->to,
            'sample_size' => $this->defaultSampleSize,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{from: \DateTimeImmutable, to: \DateTimeImmutable, sample_size: int} $data */
            $data = $form->getData();
            $sample = $this->validator->draw($hospitalId, new ReviewPeriod($data['from'], $data['to']), $data['sample_size'], $user);
            $this->addFlash('success', new TranslatableMessage('encounter.validation.flash.drawn', domain: 'encounter'));

            return $this->redirectToRoute('app_tools_encounter_validation_sample', ['id' => $hospitalId, 'sampleId' => $sample->getId()]);
        }

        $reports = [];
        foreach ($this->validation->itemsByMatcherVersion($hospitalId) as $version => $items) {
            $reports[$version] = ValidationReport::build($this->bands, $items, null);
        }

        return $this->render('@EdVisit/validation/index.html.twig', [
            'hospital' => $hospital,
            'samples' => $this->paginator->query($this->validation->samples($hospitalId))
                ->perPage(max(1, \in_array($request->query->getInt('limit'), self::PAGE_SIZES, true) ? $request->query->getInt('limit') : self::PAGE_SIZES[0]))
                ->paginate(max(1, $request->query->getInt('page', 1))),
            'reports' => $reports,
            'plausibility_report' => PlausibilityValidationReport::build($this->validation->pairItemsByPlausibility($hospitalId)),
            'form' => $form,
            'max_days' => ReviewPeriod::MAX_DAYS,
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
