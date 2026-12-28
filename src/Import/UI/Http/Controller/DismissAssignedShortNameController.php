<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Allocation\Infrastructure\Security\Voter\HospitalVoter;
use App\Import\Domain\Entity\Import;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Closes the notice about the short name an import assigned, for everyone. The name stays assigned (#3453).
 */
final class DismissAssignedShortNameController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('/import/{id}/assigned-short-name/dismiss', name: 'app_import_assigned_short_name_dismiss', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function __invoke(Import $import, Request $request): RedirectResponse
    {
        $this->denyAccessUnlessGranted(HospitalVoter::MANAGE_SHORT_NAMES, $import->getHospital());

        $importId = (int) $import->getId();
        if (!$this->isCsrfTokenValid('import_assigned_short_name_dismiss_'.$importId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $import->dismissAssignedShortName();
        $this->entityManager->flush();

        return $this->redirectToRoute('app_import_show', ['id' => $importId]);
    }
}
