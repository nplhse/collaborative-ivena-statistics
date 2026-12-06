<?php

declare(strict_types=1);

namespace App\Tests\Support\Import;

use App\Import\Application\Contracts\ImportDataRemoverInterface;
use App\Import\Application\Contracts\ImportDeletionRefusedException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Test-only data remover (#2037) that refuses the deletion of the imports a test names, like a context would that must
 * keep an import (`ImportDataRemoverInterface`, extension-points.md). No remover in `src/` refuses today, so this keeps
 * the callers' refusal branches honest. It runs first and refuses before anything is removed; every other import passes.
 *
 * The list is static because functional tests reboot the kernel between requests; call reset() in tearDown().
 */
#[AsTaggedItem(priority: 1000)]
final class RefusingImportDataRemover implements ImportDataRemoverInterface
{
    public const string REASON = 'Refused by the test remover.';

    /** @var array<int, true> */
    private static array $refusedImportIds = [];

    public static function refuse(int $importId): void
    {
        self::$refusedImportIds[$importId] = true;
    }

    public static function reset(): void
    {
        self::$refusedImportIds = [];
    }

    #[\Override]
    public function key(): string
    {
        return 'test_refusal';
    }

    #[\Override]
    public function removeForImport(int $importId): int
    {
        if (isset(self::$refusedImportIds[$importId])) {
            throw new ImportDeletionRefusedException(new TranslatableMessage(self::REASON), \sprintf('Import #%d is refused by the test remover.', $importId));
        }

        return 0;
    }
}
