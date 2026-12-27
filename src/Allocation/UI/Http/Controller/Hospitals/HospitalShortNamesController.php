<?php

declare(strict_types=1);

namespace App\Allocation\UI\Http\Controller\Hospitals;

use App\Allocation\Application\Service\HospitalPermissionAccess;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\HospitalShortName;
use App\Allocation\Domain\Enum\HospitalPermission;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameSightingRepository;
use App\Allocation\Infrastructure\Security\Voter\HospitalVoter;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\UI\Http\LinkedFlashMessage;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The IVENA short names of a hospital in its settings (#2646): users with import permission see the names, release
 * them and assign unassigned names that were found in files of hospitals they may import for. Every change is audited.
 */
#[IsGranted('ROLE_USER')]
final class HospitalShortNamesController extends AbstractController
{
    private const string CSRF_PREFIX = 'hospital_short_name_';

    public function __construct(
        private readonly HospitalShortNameRepository $shortNameRepository,
        private readonly HospitalShortNameSightingRepository $sightingRepository,
        private readonly HospitalPermissionAccess $hospitalPermissionAccess,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditContext $auditContext,
    ) {
    }

    #[Route('/hospitals/{id}/edit/short-names', name: 'app_hospitals_edit_short_names', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function index(Hospital $hospital, #[CurrentUser] User $user): Response
    {
        $this->denyAccessUnlessGranted(HospitalVoter::MANAGE_SHORT_NAMES, $hospital);

        $names = $this->shortNameRepository->findForHospital($hospital);
        $unassigned = $this->shortNameRepository->findUnassignedSightedIn($this->importHospitalIds($user));

        return $this->render('@Allocation/hospitals/short_names/index.html.twig', [
            'hospital' => $hospital,
            'names' => $names,
            'unassigned' => $unassigned,
            // Where a name was found is shown only for hospitals the user may see.
            'sightings' => $this->sightingRepository->findForShortNames(
                [...$names, ...$unassigned],
                $this->hospitalPermissionAccess->isAdministrator($user)
                    ? null
                    : $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission($user, HospitalPermission::View),
            ),
            'csrfPrefix' => self::CSRF_PREFIX,
        ]);
    }

    #[Route('/hospitals/{id}/edit/short-names/{shortName}/assign', name: 'app_hospitals_edit_short_names_assign', requirements: ['id' => '\d+', 'shortName' => '\d+'], methods: ['POST'])]
    public function assign(Request $request, Hospital $hospital, int $shortName, #[CurrentUser] User $user): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->denyAccessUnlessGranted(HospitalVoter::MANAGE_SHORT_NAMES, $hospital);
        $name = $this->validName($request, $shortName);

        // Only an unassigned name found in files of a hospital the user may import for (#2646).
        $offered = array_map(
            static fn (HospitalShortName $candidate): ?int => $candidate->getId(),
            $this->shortNameRepository->findUnassignedSightedIn($this->importHospitalIds($user)),
        );
        if (!\in_array($name->getId(), $offered, true)) {
            throw $this->createNotFoundException('Short name not found.');
        }

        $name->setHospital($hospital);
        $this->flush('hospital.short_name.assigned', $hospital, $name);
        $this->addFlash('success', new LinkedFlashMessage(
            new TranslatableMessage('hospital_short_names.flash.assigned', ['name' => $name->getName()], 'allocation'),
            new TranslatableMessage('hospital_short_names.flash.show_imports', domain: 'allocation'),
            $this->generateUrl('app_import_index', ['hospitalId' => $hospital->getId()]),
        ));

        return $this->redirectToRoute('app_hospitals_edit_short_names', ['id' => $hospital->getId()]);
    }

    #[Route('/hospitals/{id}/edit/short-names/{shortName}/release', name: 'app_hospitals_edit_short_names_release', requirements: ['id' => '\d+', 'shortName' => '\d+'], methods: ['POST'])]
    public function release(Request $request, Hospital $hospital, int $shortName): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->denyAccessUnlessGranted(HospitalVoter::MANAGE_SHORT_NAMES, $hospital);
        $name = $this->validName($request, $shortName);
        if ($name->getHospital()?->getId() !== $hospital->getId()) {
            throw $this->createNotFoundException('Short name not found.');
        }

        $name->setHospital(null);
        $this->flush('hospital.short_name.released', $hospital, $name);
        $this->addFlash('success', new TranslatableMessage('hospital_short_names.flash.released', ['name' => $name->getName()], 'allocation'));

        return $this->redirectToRoute('app_hospitals_edit_short_names', ['id' => $hospital->getId()]);
    }

    private function validName(Request $request, int $shortNameId): HospitalShortName
    {
        if (!$this->isCsrfTokenValid(self::CSRF_PREFIX.$shortNameId, $request->getPayload()->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $name = $this->shortNameRepository->find($shortNameId);
        if (!$name instanceof HospitalShortName) {
            throw $this->createNotFoundException('Short name not found.');
        }

        return $name;
    }

    /**
     * @return list<int>
     */
    private function importHospitalIds(User $user): array
    {
        return $this->hospitalPermissionAccess->resolveHospitalIdsWithPermission($user, HospitalPermission::Import);
    }

    private function flush(string $intent, Hospital $hospital, HospitalShortName $name): void
    {
        $this->auditContext->beginIntent($intent, ['hospital_id' => $hospital->getId(), 'short_name_id' => $name->getId()]);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }
}
