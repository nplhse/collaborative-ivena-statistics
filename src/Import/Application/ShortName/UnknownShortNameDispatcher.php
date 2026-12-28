<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Import\Application\DTO\ImportSummary;
use App\Import\Application\Message\StoreUnknownShortNamesMessage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Unknown short names of an allocation or closure run go to the list in a message (#2647, #2669), so a failure there
 * cannot fail the import. Only the names of this run are used; no stored file is read again (#3264).
 */
final readonly class UnknownShortNameDispatcher
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function afterRun(Import $import, ImportSummary $summary, bool $firstRun): void
    {
        $hospitalId = $import->getHospital()?->getId();
        $report = $summary->shortNameReport;
        if (null !== $hospitalId && $report instanceof ImportShortNameReport && [] !== $report->unknownNameRows) {
            $this->bus->dispatch(new StoreUnknownShortNamesMessage($hospitalId, $report->unknownNameRows, $firstRun));
        }
    }
}
