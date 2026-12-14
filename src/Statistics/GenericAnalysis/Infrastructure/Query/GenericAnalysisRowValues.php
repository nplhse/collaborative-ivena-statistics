<?php

declare(strict_types=1);

namespace App\Statistics\GenericAnalysis\Infrastructure\Query;

/**
 * Turns the raw column values of a generic analysis result row into the values of the result DTOs. Shared by the
 * allocation and the hospital analysis query; the database driver may deliver numbers as strings.
 */
final class GenericAnalysisRowValues
{
    public static function metric(mixed $value): int|float|null
    {
        if (null === $value) {
            return null;
        }

        if (\is_int($value)) {
            return $value;
        }

        if (\is_float($value)) {
            return $value;
        }

        if (\is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return is_numeric($value) ? (float) $value : null;
    }

    public static function bucket(mixed $value): int|string|float|null
    {
        if (null === $value) {
            return null;
        }

        if (\is_bool($value)) {
            return $value ? 1 : 0;
        }

        // pdo_pgsql delivers integer columns (month, urgency code, entity ids) as int; they stay int (#2119).
        if (\is_int($value) || \is_float($value)) {
            return $value;
        }

        if (\is_string($value) && is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        return (string) $value;
    }
}
