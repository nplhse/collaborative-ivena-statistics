<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Import\Application\Contracts\ImportDeletionRefusedException;
use App\Import\Application\Service\ImportDeletionService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[IsGranted('ROLE_PARTICIPANT')]
final class DeleteImportController extends AbstractController
{
    public function __construct(
        private readonly ImportDeletionService $importDeletionService,
        private readonly ManagerRegistry $managerRegistry,
    ) {
    }

    #[Route('/import/{id}/delete', name: 'app_import_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    #[IsGranted(ImportVoter::DELETE, subject: 'import')]
    public function __invoke(Import $import, Request $request): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $importId = (int) $import->getId();

        if (!$this->isCsrfTokenValid('import_delete_'.$importId, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if (ImportStatus::RUNNING === $import->getStatus()) {
            $this->addFlash('error', new TranslatableMessage('flash.import.delete_running_blocked', domain: 'import'));

            return $this->redirectToRoute('app_import_show', ['id' => $importId]);
        }

        try {
            $this->importDeletionService->delete($import);
        } catch (ImportDeletionRefusedException $refusal) {
            // The removal rolled back; a failed transaction closes the entity manager.
            $this->managerRegistry->resetManager();
            $this->addFlash('error', $refusal->reason);

            return $this->redirectToRoute('app_import_show', ['id' => $importId]);
        }

        $this->addFlash('success', new TranslatableMessage('flash.import.deleted', domain: 'import'));

        return $this->redirectToRoute('app_import_index');
    }
}
