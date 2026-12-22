<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Import\Application\Contracts\ImportDataRemoverInterface;

/**
 * The stays of an import go with its encounter records (InpatientStayHandler); this remover only shows that the
 * core calls a plugin's remover with the import id.
 */
final readonly class InpatientStayImportDataRemover implements ImportDataRemoverInterface
{
    #[\Override]
    public function key(): string
    {
        return 'inpatient_stay_test';
    }

    #[\Override]
    public function removeForImport(int $importId): int
    {
        InpatientStayHookCalls::record('remove:'.$importId);

        return 0;
    }
}
