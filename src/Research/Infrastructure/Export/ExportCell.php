<?php

declare(strict_types=1);

namespace App\Research\Infrastructure\Export;

use App\Shared\Application\Export\CsvFormulaEscaper;

/**
 * The CSV text of one value of an export result row.
 */
final class ExportCell
{
    public static function text(mixed $value): string
    {
        return match (true) {
            null === $value => '',
            \is_bool($value) => $value ? 'true' : 'false',
            // Numbers arrive as strings from PDO and stay as they are; other text is protected against formulas (#1690).
            \is_string($value) => is_numeric($value) ? $value : CsvFormulaEscaper::escape($value),
            \is_scalar($value) => (string) $value,
            default => CsvFormulaEscaper::escape((string) json_encode($value, \JSON_THROW_ON_ERROR)),
        };
    }
}
