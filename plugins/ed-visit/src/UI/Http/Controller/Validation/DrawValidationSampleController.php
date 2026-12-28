<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Http\Controller\Validation;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\User\Domain\Entity\User;
use Cois\Plugin\EdVisit\Application\Contract\MatchValidatorInterface;
use Cois\Plugin\EdVisit\Application\Review\ReviewPeriod;
use Cois\Plugin\EdVisit\EdVisitBundle;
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

/**
 * Draws a new validation sample of one hospital (#1057) on its own page (#1402): the primary action of the
 * hospital's validation page. After drawing, the new sample opens.
 */
#[IsGranted('ROLE_ENCOUNTER_BETA')]
final class DrawValidationSampleController extends AbstractController
{
    public function __construct(
        private readonly MatchValidatorInterface $validator,
        private readonly ReviewContextResolver $contexts,
        #[Autowire(param: 'ed_visit.validation.sample_size')]
        private readonly int $defaultSampleSize,
    ) {
    }

    #[Route('/tools/encounter-review/{id}/validation/new', name: 'app_tools_encounter_validation_new', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function __invoke(Request $request, Hospital $hospital, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, EdVisitBundle::pluginKey()));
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
            $this->addFlash('success', new TranslatableMessage('encounter.validation.flash.drawn', domain: 'EdVisit'));

            return $this->redirectToRoute('app_tools_encounter_validation_sample', ['id' => $hospitalId, 'sampleId' => $sample->getId()]);
        }

        return $this->render('@EdVisit/validation/new.html.twig', [
            'hospital' => $hospital,
            'form' => $form,
            'max_days' => ReviewPeriod::MAX_DAYS,
        ], new Response(null, $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
