<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Allocation\Application\Hospital\UploadAuthority\UploadAuthority;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Allocation\Infrastructure\Repository\HospitalShortNameRepository;
use App\Import\Application\Message\ImportAllocationsMessage;
use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\Service\ImportRunLifecycle;
use App\Import\Application\Service\ImportUploadTargets;
use App\Import\Application\ShortName\ImportNameSuggestion;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportRun;
use App\Import\Domain\Enum\ImportRunTrigger;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Domain\Enum\ImportType;
use App\Import\Infrastructure\Repository\ImportRepository;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Form\ImportForOtherHospitalType;
use App\Shared\Application\RateLimit\ClientRateLimit;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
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
        private readonly ImportRunLifecycle $runLifecycle,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $em,
        private readonly AuditContext $auditContext,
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

        // Only a hospital whose rows the file held, and only with the import permission for it.
        $otherHospitalRows = $import->getShortNameReport()->otherHospitalRows ?? [];
        $type = $import->getType();
        if (!\in_array($type, self::TYPES, true) || !\array_key_exists($hospitalId, $otherHospitalRows)) {
            throw $this->createNotFoundException();
        }
        $target = $this->hospitalRepository->findById($hospitalId);
        if (!$target instanceof Hospital || !$this->uploadTargets->canUpload($user, $type, $hospitalId)) {
            throw $this->createAccessDeniedException();
        }

        $checksum = $import->getFileChecksum();
        $existingId = null === $checksum ? null : $this->importRepository->findIdWithChecksum($type, $hospitalId, $checksum);
        if (null !== $existingId) {
            return $this->redirectToRoute('app_import_show', ['id' => $existingId]);
        }

        if (!$this->fileStorage->exists($import->getFilePath())) {
            $this->addFlash('warning', new TranslatableMessage('flash.import.for_other_hospital.file_missing', domain: 'import'));

            return $this->redirectToRoute('app_import_show', ['id' => $import->getId()]);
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
        $copy = $this->createCopy($import, $type, $target, $createdBy, (string) $form->get('name')->getData());
        if ($confirmsAuthority) {
            $this->uploadAuthority->confirm($createdBy, $target, $request->getLocale());
        }
        $this->auditContext->beginIntent('import.created', ['source_import_id' => $import->getId()]);
        try {
            $this->em->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $copyId = (int) $copy->getId();
        // Registration and message are committed together; a failure leaves neither behind.
        $this->runLifecycle->register(
            $copyId,
            ImportRunTrigger::Upload,
            $userId,
            null,
            function (ImportRun $run) use ($copyId, $userId, $type): void {
                $this->bus->dispatch(ImportType::CLOSURE === $type
                    ? new ImportClosuresMessage($copyId, $run->getId()->toRfc4122(), $userId)
                    : new ImportAllocationsMessage($copyId, $run->getId()->toRfc4122(), $userId));
            },
        );

        $this->addFlash('success', new TranslatableMessage('flash.import.created', domain: 'import'));

        return $this->redirectToRoute('app_import_processing', ['id' => $copyId]);
    }

    private function createCopy(Import $source, ImportType $type, Hospital $target, User $user, string $name): Import
    {
        $copy = new Import()
            ->setName($name)
            ->setHospital($target)
            ->setCreatedBy($user)
            ->setType($type)
            ->setStatus(ImportStatus::PENDING)
            ->setFilePath((string) $source->getFilePath())
            ->setFileExtension($source->getFileExtension() ?? 'csv')
            ->setFileMimeType((string) $source->getFileMimeType())
            ->setFileSize((int) $source->getFileSize())
            ->setFileChecksum($source->getFileChecksum())
            ->setCopiedFromOtherHospital(true)
            ->setRunCount(0)
            ->setRunTime(0)
            ->setRowCount(0);
        $this->em->persist($copy);

        return $copy;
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
