<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Catalog;

use Cois\Plugin\EdVisit\Application\Contract\MtsCatalogFirstSeenReaderInterface;
use Cois\Plugin\EdVisit\Domain\Enum\MtsCatalogKind;
use Doctrine\ORM\EntityManagerInterface;

/**
 * One-time backfill of ADR 032 (#1157): codes already stored in `encounter` (initial triage and retriage) that
 * resolve to nothing become provisional catalog entries, as the import does for new visits. The first-seen time is
 * the creation time of the oldest stored encounter with the code. Idempotent: a second run creates nothing.
 */
final readonly class MtsCatalogFirstSeenBackfill
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private MtsCatalogFirstSeenWriter $writer,
        private MtsCatalogFirstSeenReaderInterface $reader,
    ) {
    }

    /**
     * @return array{diagram: list<string>, indicator: list<string>} created codes per kind
     */
    public function run(): array
    {
        return $this->entityManager->wrapInTransaction(fn (): array => [
            MtsCatalogKind::Diagram->value => $this->writer->record(MtsCatalogKind::Diagram, $this->reader->storedCodes(MtsCatalogKind::Diagram), ['source' => 'backfill']),
            MtsCatalogKind::Indicator->value => $this->writer->record(MtsCatalogKind::Indicator, $this->reader->storedCodes(MtsCatalogKind::Indicator), ['source' => 'backfill']),
        ]);
    }
}
