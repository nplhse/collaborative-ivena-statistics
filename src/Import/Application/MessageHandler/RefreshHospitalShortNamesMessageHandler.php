<?php

declare(strict_types=1);

namespace App\Import\Application\MessageHandler;

use App\Allocation\Application\Hospital\ShortName\HospitalShortNameBackfill;
use App\Import\Application\Message\RefreshHospitalShortNamesMessage;
use App\Import\Application\ShortName\ImportShortNameCollector;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the stored files of one hospital and stores their short names like the backfill command does, except that new
 * names stay unassigned (#2647, ADR 055): a file uploaded for the wrong hospital must not give that hospital its name.
 */
#[AsMessageHandler]
final readonly class RefreshHospitalShortNamesMessageHandler
{
    public function __construct(
        private ImportShortNameCollector $collector,
        private HospitalShortNameBackfill $backfill,
    ) {
    }

    public function __invoke(RefreshHospitalShortNamesMessage $message): void
    {
        $collection = $this->collector->collect($message->hospitalId);
        $this->backfill->run($collection->observations, write: true, assignNew: false);
    }
}
