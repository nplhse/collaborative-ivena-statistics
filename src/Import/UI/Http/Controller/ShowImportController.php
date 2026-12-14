<?php

declare(strict_types=1);

namespace App\Import\UI\Http\Controller;

use App\Import\Application\Retention\RawDataRetentionPeriod;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Security\Voter\ImportVoter;
use App\Import\UI\Http\Presenter\ImportDetailViewFactory;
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
        #[Autowire(param: 'app.import.raw_data_retention.retention_period')]
        private readonly string $rawDataRetentionPeriod,
    ) {
    }

    #[Route('/import/{id}', name: 'app_import_show')]
    #[IsGranted(ImportVoter::VIEW, subject: 'import')]
    public function __invoke(Import $import): Response
    {
        return $this->render('@Import/show.html.twig', [
            'import' => $import,
            'detail' => $this->detailViewFactory->create($import),
            'source_file_available' => $this->fileStorage->exists($import->getFilePath()),
            'raw_data_retention' => RawDataRetentionPeriod::fromString($this->rawDataRetentionPeriod),
        ]);
    }
}
