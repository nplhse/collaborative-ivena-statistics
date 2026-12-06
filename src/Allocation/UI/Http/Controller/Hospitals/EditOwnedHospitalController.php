<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Hospitals;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Security\Voter\HospitalVoter;
use App\Allocation\UI\Form\HospitalParticipantAddressEditType;
use App\Allocation\UI\Form\HospitalParticipantEditType;
use App\Allocation\UI\Form\HospitalParticipationEditType;
use App\Import\Application\Cycle\ImportCycleAssessment;
use App\Import\Application\Cycle\ImportCycleMonitor;
use App\Shared\Infrastructure\Audit\AuditContext;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormTypeInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[IsGranted('ROLE_PARTICIPANT')]
final class EditOwnedHospitalController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditContext $auditContext,
        private readonly ImportCycleMonitor $importCycles,
    ) {
    }

    #[Route('/hospitals/{id}/edit', name: 'app_hospitals_edit', methods: ['GET', 'POST'])]
    public function editGeneral(Request $request, Hospital $hospital): Response
    {
        return $this->handleEdit(
            $request,
            $hospital,
            HospitalParticipantEditType::class,
            'general'
        );
    }

    #[Route('/hospitals/{id}/edit/address', name: 'app_hospitals_edit_address', methods: ['GET', 'POST'])]
    public function editAddress(Request $request, Hospital $hospital): Response
    {
        return $this->handleEdit(
            $request,
            $hospital,
            HospitalParticipantAddressEditType::class,
            'address'
        );
    }

    #[Route('/hospitals/{id}/edit/participation', name: 'app_hospitals_edit_participation', methods: ['GET', 'POST'])]
    public function editParticipation(Request $request, Hospital $hospital): Response
    {
        return $this->handleEdit(
            $request,
            $hospital,
            HospitalParticipationEditType::class,
            'participation'
        );
    }

    /**
     * Usual upload cycle derived from the hospital's history and the rhythm that fits it, as a hint while no rhythm
     * is chosen (ADR 050); null once a rhythm is chosen or without enough uploads for a usual cycle.
     *
     * @return array{observedCycleDays: int, rhythm: SubmissionRhythm}|null
     */
    private function rhythmSuggestion(Hospital $hospital): ?array
    {
        $hospitalId = $hospital->getId();
        if (null === $hospitalId || $hospital->getSubmissionRhythm() instanceof SubmissionRhythm) {
            return null;
        }

        $assessment = $this->importCycles->assessment($hospitalId);
        if (!$assessment instanceof ImportCycleAssessment) {
            return null;
        }

        return [
            'observedCycleDays' => $assessment->expectedCycleDays,
            'rhythm' => SubmissionRhythm::suggestedForCycle($assessment->expectedCycleDays),
        ];
    }

    /**
     * @phpstan-param class-string<FormTypeInterface<mixed>> $formType
     *
     * @psalm-param class-string<FormTypeInterface> $formType
     */
    private function handleEdit(Request $request, Hospital $hospital, string $formType, string $section): Response
    {
        $this->denyAccessUnlessGranted(HospitalVoter::EDIT, $hospital);

        $form = $this->createForm($formType, $hospital);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->auditContext->beginIntent('hospital.participant.updated', ['section' => $section]);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }

            $this->addFlash('success', new TranslatableMessage('flash.hospital.updated', domain: 'allocation'));

            return $this->redirectToRoute('app_explore_hospital_show', ['publicId' => $hospital->getPublicIdString()]);
        }

        return $this->render('@Allocation/hospitals/edit_owned.html.twig', [
            'hospital' => $hospital,
            'form' => $form,
            'activeSection' => $section,
            'rhythmSuggestion' => 'participation' === $section ? $this->rhythmSuggestion($hospital) : null,
        ]);
    }
}
