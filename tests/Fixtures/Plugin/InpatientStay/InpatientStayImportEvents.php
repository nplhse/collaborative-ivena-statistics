<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Application\Event\EncountersImported;
use App\Import\Application\Event\ImportCompleted;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class InpatientStayImportEvents
{
    #[AsEventListener]
    public function onImportCompleted(ImportCompleted $event): void
    {
        InpatientStayHookCalls::record('import_completed:'.$event->importId);
    }

    #[AsEventListener]
    public function onEncountersImported(EncountersImported $event): void
    {
        InpatientStayHookCalls::record('encounters_imported:'.$event->importId);
    }
}
