<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\UI\Import;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Application\Security\EncounterAttribute;
use App\Encounter\Application\Security\EncounterGrantSubject;
use App\Import\Application\Contracts\ImportDetailSectionProviderInterface;
use App\Import\Application\DTO\ImportDetailSection;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use Cois\Plugin\EdVisit\EdVisitBundle;
use Cois\Plugin\EdVisit\Infrastructure\Query\MatchCarryOverReportQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Shows on an allocation import how many match decisions its last reprocess carried over, dropped or found
 * ambiguous, or that they wait for the next successful run, and on an `ed_visit` import how many visits with changed
 * times kept their encounter and what became of their decisions (ADR 050, #2108). Only for people who may review the
 * hospital's matches: the counts are part of the match review.
 */
final readonly class MatchCarryOverImportSection implements ImportDetailSectionProviderInterface
{
    public function __construct(
        private MatchCarryOverReportQuery $reports,
        private AuthorizationCheckerInterface $authorization,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[\Override]
    public function section(int $importId): ?ImportDetailSection
    {
        $import = $this->entityManager->find(Import::class, $importId);
        $hospital = $import?->getHospital();
        if (null === $import || !\in_array($import->getType(), [ImportType::ALLOCATION, ImportType::ENCOUNTER], true) || !$hospital instanceof Hospital
            || !$this->authorization->isGranted(EncounterAttribute::REVIEW, new EncounterGrantSubject($hospital, EdVisitBundle::pluginKey()))) {
            return null;
        }

        $report = $this->reports->forImport($importId);
        if (null === $report) {
            return null;
        }

        return new ImportDetailSection('@EdVisit/import/_match_carry_over.html.twig', [
            'carry_over' => $report,
            'ed_visit' => ImportType::ENCOUNTER === $import->getType(),
            'hospital_id' => $hospital->getId(),
        ]);
    }
}
