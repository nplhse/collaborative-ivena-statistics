<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

use App\Import\Application\DTO\ImportSummary;
use App\Import\Application\Message\RefreshHospitalShortNamesMessage;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\ValueObject\ImportShortNameReport;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * New short names go to the list after an allocation or closure run (#2647, #2669), so a failure there cannot fail
 * the import.
 */
final readonly class ShortNameRefresh
{
    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function afterRun(Import $import, ImportSummary $summary): void
    {
        $hospitalId = $import->getHospital()?->getId();
        $report = $summary->shortNameReport;
        if (null !== $hospitalId && $report instanceof ImportShortNameReport && [] !== $report->unknownNameRows) {
            $this->bus->dispatch(new RefreshHospitalShortNamesMessage($hospitalId));
        }
    }
}
