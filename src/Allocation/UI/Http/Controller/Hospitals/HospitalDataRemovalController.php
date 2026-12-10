<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Hospitals;

use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemovalRefusedException;
use App\Allocation\Application\HospitalDataRemoval\HospitalDataRemover;
use App\Allocation\Application\Security\HospitalDataRemovalAttribute;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalDataRemovalRun;
use App\Allocation\UI\Form\HospitalDataRemovalType;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Danger action: remove all data of a hospital (#1539, ADR 052 section 9). The responsible person or an
 * administrator sees what would be removed, types the hospital name and starts the removal; the page of the run
 * then ticks off the steps as the background job finishes them.
 */
#[IsGranted('ROLE_USER')]
final class HospitalDataRemovalController extends AbstractController
{
    public function __construct(
        private readonly HospitalDataRemover $remover,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/hospitals/{id}/edit/data-removal', name: 'app_hospitals_edit_data_removal', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function remove(Request $request, Hospital $hospital): Response
    {
        $this->denyAccessUnlessGranted(HospitalDataRemovalAttribute::REMOVE, $hospital);

        $hospitalName = (string) $hospital->getName();
        $form = $this->createForm(HospitalDataRemovalType::class, null, ['hospital_name' => $hospitalName]);
        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $this->denyAccessUnlessGranted('IS_AUTHENTICATED_FULLY');
        }

        // A removal that started meanwhile (another tab) is refused by the remover.
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{confirmName: string} $data */
            $data = $form->getData();
            if (trim($data['confirmName']) !== trim($hospitalName)) {
                $form->get('confirmName')->addError(new FormError($this->translator->trans('hospital_data_removal.field.confirm_name_mismatch', [], 'allocation')));
            } else {
                $actor = $this->getUser();
                try {
                    $run = $this->remover->request($hospital, $actor instanceof User ? $actor : null);
                } catch (HospitalDataRemovalRefusedException $refused) {
                    $this->addFlash('error', $refused->message());

                    return $this->redirectToRoute('app_hospitals_edit_data_removal', ['id' => $hospital->getId()]);
                }

                $this->addFlash('success', new TranslatableMessage('hospital_data_removal.flash.requested', domain: 'allocation'));

                return $this->redirectToRoute('app_hospital_data_removal_run', ['id' => $run->getId()]);
            }
        }

        return $this->render('@Allocation/hospitals/data_removal/index.html.twig', [
            'hospital' => $hospital,
            'preview' => $hospital->isDataRemovalPending() ? [] : $this->remover->preview($hospital),
            'lastRun' => $this->entityManager->getRepository(HospitalDataRemovalRun::class)->findOneBy(['hospital' => $hospital], ['id' => 'DESC']),
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    #[Route('/hospitals/data-removal/{id}', name: 'app_hospital_data_removal_run', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function run(HospitalDataRemovalRun $run): Response
    {
        $this->denyAccessUnlessGranted(HospitalDataRemovalAttribute::VIEW_RUN, $run);

        return $this->render('@Allocation/hospitals/data_removal/run.html.twig', ['run' => $run]);
    }

    /** The step list alone, which the run page reloads until the run is finished. */
    #[Route('/hospitals/data-removal/{id}/progress', name: 'app_hospital_data_removal_run_progress', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function progress(HospitalDataRemovalRun $run): Response
    {
        $this->denyAccessUnlessGranted(HospitalDataRemovalAttribute::VIEW_RUN, $run);

        return $this->render('@Allocation/hospitals/data_removal/_progress.html.twig', ['run' => $run]);
    }
}
