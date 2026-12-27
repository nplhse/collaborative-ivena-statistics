<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Allocation\Application\Hospital\UploadAuthority\UploadAuthority;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Import\Application\Service\ImportCreator;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportUploadTargets;
use App\Import\Application\ShortName\ImportNameSuggestion;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Form\ImportForOtherHospitalType;
use App\Shared\Application\RateLimit\ClientRateLimit;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\FileNotFoundException;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Imports the stored file of an allocation or closure import for a hospital whose rows the file held (#2647, #2669,
 * ADR 055). Both imports use the same stored file (#2648); type, hospital and file are fixed, only the name can be
 * changed.
 */
#[IsGranted('ROLE_PARTICIPANT')]
final class ImportForOtherHospitalController extends AbstractController
{
    private const array TYPES = [ImportType::ALLOCATION, ImportType::CLOSURE];

    public function __construct(
        private readonly HospitalRepository $hospitalRepository,
        private readonly HospitalShortNameRepository $shortNameRepository,
        private readonly ImportRepository $importRepository,
        private readonly ImportUploadTargets $uploadTargets,
        private readonly UploadAuthority $uploadAuthority,
        private readonly ImportFileStorage $fileStorage,
        private readonly ImportCreator $importCreator,
        private readonly EntityManagerInterface $em,
        private readonly ClientRateLimit $clientRateLimit,
    ) {
    }

    #[Route('/import/{id}/for-hospital/{hospitalId}', name: 'app_import_for_other_hospital', requirements: ['id' => Requirement::DIGITS, 'hospitalId' => Requirement::DIGITS], methods: ['GET', 'POST'])]
    #[IsGranted(ImportVoter::VIEW, subject: 'import')]
    public function __invoke(
        Request $request,
        Import $import,
        int $hospitalId,
        #[Autowire(service: 'limiter.import_create')]
        RateLimiterFactory $importCreateLimiter,
    ): Response {
        $user = $this->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            throw $this->createAccessDeniedException();
        }

        // Only a hospital whose rows the file held, and only with the import permission for it, by the user who uploaded the file (#3403).
        $otherHospitalRows = $import->getShortNameReport()->otherHospitalRows ?? [];
        $type = $import->getType();
        if (!\in_array($type, self::TYPES, true) || !\array_key_exists($hospitalId, $otherHospitalRows)) {
            throw $this->createNotFoundException();
        }
        $target = $this->hospitalRepository->findById($hospitalId);
        if (!$target instanceof Hospital || !$this->uploadTargets->canImportFileFor($user, $import, $hospitalId)) {
            throw $this->createAccessDeniedException();
        }

        $checksum = $import->getFileChecksum();
        $existingId = null === $checksum ? null : $this->importRepository->findIdWithChecksum($type, $hospitalId, $checksum);
        if (null !== $existingId) {
            return $this->redirectToRoute('app_import_show', ['id' => $existingId]);
        }

        if (!$this->fileStorage->exists($import->getFilePath())) {
            return $this->redirectWithoutFile($import);
        }

        $confirmsAuthority = $this->uploadAuthority->isRequired($user, $target);
        $form = $this->createForm(ImportForOtherHospitalType::class, ['name' => $this->suggestName($import, $target)], [
            'confirms_authority' => $confirmsAuthority,
        ]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('@Import/for_other_hospital.html.twig', [
                'import' => $import,
                'target' => $target,
                'rows' => $otherHospitalRows[$hospitalId],
                'form' => $form->createView(),
            ]);
        }

        $userId = (int) $user->getId();
        if (!$this->clientRateLimit->acceptUserAndIp($importCreateLimiter, 'import_create', (string) $userId, $request)) {
            $this->addFlash('warning', new TranslatableMessage('flash.import.rate_limited', domain: 'import'));

            return $this->redirectToRoute('app_import_for_other_hospital', ['id' => $import->getId(), 'hospitalId' => $hospitalId]);
        }

        /** @var User $createdBy */
        $createdBy = $this->em->getReference(User::class, $userId);
        try {
            // A file of its own, so nobody waits here; the worker lets both imports share one again (#3275).
            $filePath = $this->fileStorage->copy((string) $import->getFilePath());
        } catch (FileNotFoundException) {
            // The file was deleted after the check above.
            return $this->redirectWithoutFile($import);
        }
        $copy = $this->createCopy($import, $type, $target, $createdBy, (string) $form->get('name')->getData(), $filePath);
        if ($confirmsAuthority) {
            $this->uploadAuthority->confirm($createdBy, $target, $request->getLocale());
        }
        $copyId = $this->importCreator->create($copy, ['source_import_id' => $import->getId()]);

        $this->addFlash('success', new TranslatableMessage('flash.import.created', domain: 'import'));

        return $this->redirectToRoute('app_import_processing', ['id' => $copyId]);
    }

    private function redirectWithoutFile(Import $import): RedirectResponse
    {
        $this->addFlash('warning', new TranslatableMessage('flash.import.for_other_hospital.file_missing', domain: 'import'));

        return $this->redirectToRoute('app_import_show', ['id' => $import->getId()]);
    }

    private function createCopy(Import $source, ImportType $type, Hospital $target, User $user, string $name, string $filePath): Import
    {
        return new Import()
            ->setName($name)
            ->setHospital($target)
            ->setCreatedBy($user)
            ->setType($type)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath($filePath)
            ->setFileExtension($source->getFileExtension() ?? 'csv')
            ->setFileMimeType((string) $source->getFileMimeType())
            ->setFileSize((int) $source->getFileSize())
            ->setFileChecksum($source->getFileChecksum())
            ->setCopiedFromOtherHospital(true)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
    }

    /** The source name with the source hospital's name, city and short names replaced by the target's. */
    private function suggestName(Import $source, Hospital $target): string
    {
        $from = $source->getHospital();
        if (!$from instanceof Hospital) {
            return (string) $source->getName();
        }

        $targetName = (string) $target->getName();
        $replacements = [(string) $from->getName() => $targetName, $from->getAddress()->getCity() => $target->getAddress()->getCity()];
        foreach ($this->shortNameRepository->findForHospital($from) as $shortName) {
            $replacements[$shortName->getName()] ??= $targetName;
        }

        return ImportNameSuggestion::suggest((string) $source->getName(), $replacements);
    }
}
