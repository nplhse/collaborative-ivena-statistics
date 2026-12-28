<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Import\Application\Retention\RawDataRetentionPeriod;
use App\Import\Application\Service\ImportFileSharing;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Http\Presenter\ImportDetailViewFactory;
use App\Import\UI\Http\Presenter\ShortName\ImportOtherHospitalRowsViewFactory;
use App\Import\UI\Http\Presenter\ShortName\ImportUnknownShortNameViewFactory;
use App\User\Domain\Entity\User;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_PARTICIPANT')]
final class ShowImportController extends AbstractController
{
    public function __construct(
        private readonly ImportDetailViewFactory $detailViewFactory,
        private readonly ImportFileStorage $fileStorage,
        private readonly ImportOtherHospitalRowsViewFactory $otherHospitalRows,
        private readonly ImportUnknownShortNameViewFactory $unknownShortNames,
        private readonly ImportFileSharing $fileSharing,
        private readonly ClockInterface $clock,
        #[Autowire(param: 'app.import.raw_data_retention.retention_period')]
        private readonly string $rawDataRetentionPeriod,
    ) {
    }

    #[Route('/import/{id}', name: 'app_import_show', requirements: ['id' => '\d+'])]
    #[IsGranted(ImportVoter::VIEW, subject: 'import')]
    public function __invoke(Import $import): Response
    {
        $user = $this->getUser();
        // Other imports of the same stored file (#2648): linked when the user may view them, otherwise only counted.
        $sharedWith = $this->fileSharing->otherImports($import);
        $sharedVisible = array_values(array_filter($sharedWith, fn (Import $other): bool => $this->isGranted(ImportVoter::VIEW, $other)));

        return $this->render('@Import/show.html.twig', [
            'import' => $import,
            'detail' => $this->detailViewFactory->create($import),
            'source_file_available' => $this->fileStorage->exists($import->getFilePath()),
            'assigned_short_name' => $import->getRecentlyAssignedShortName($this->clock->now()),
            'other_hospital_rows' => $user instanceof User ? $this->otherHospitalRows->create($import, $user) : [],
            'unknown_names' => $this->unknownShortNames->create($import),
            'shared_file' => ['count' => \count($sharedWith), 'visible' => $sharedVisible],
            'raw_data_retention' => RawDataRetentionPeriod::fromString($this->rawDataRetentionPeriod),
        ]);
    }
}
