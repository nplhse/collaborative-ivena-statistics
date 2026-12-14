<?php

declare(strict_types=1);

namespace App\Import\UI\Http;

use App\Import\Application\DTO\ImportBulkActionResult;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Flash messages for a bulk action on imports (#720): how many were handled and why others were skipped.
 *
 * Shared by the bulk action of the import list and "Reprocess all affected imports" of the import quality page
 * (#2113), so both report the same way.
 */
final class ImportBulkActionFlashes
{
    /**
     * @return list<array{type: string, message: string}>
     */
    public static function for(TranslatorInterface $translator, ImportBulkActionResult $result, string $handledKey): array
    {
        $flashes = [];
        if ($result->handled > 0) {
            $flashes[] = ['type' => 'success', 'message' => self::trans($translator, $handledKey, ['count' => $result->handled])];
        }

        $reasons = $result->skippedByReason();
        if ([] === $reasons) {
            return $flashes;
        }

        $parts = array_map(
            static fn (array $entry): string => self::trans($translator, 'flash.import.bulk.reason.'.$entry['reason']->value, ['count' => $entry['count']]),
            $reasons,
        );
        $flashes[] = ['type' => $result->handled > 0 ? 'warning' : 'error', 'message' => self::trans($translator, 'flash.import.bulk.skipped', [
            'count' => $result->skippedCount(),
            'reasons' => implode(', ', $parts),
        ])];

        return $flashes;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private static function trans(TranslatorInterface $translator, string $key, array $parameters): string
    {
        return $translator->trans($key, $parameters, 'import');
    }
}
