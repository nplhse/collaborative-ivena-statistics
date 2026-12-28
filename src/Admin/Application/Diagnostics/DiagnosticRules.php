<?php

declare(strict_types=1);

namespace App\Admin\Application\Diagnostics;

/**
 * Ratings of the system diagnostics page (#2666), kept apart from reading the values so they can be tested.
 */
final class DiagnosticRules
{
    /** Larger differences between the PHP clock and the database clock get a warning. */
    public const float MAX_CLOCK_SKEW_SECONDS = 5.0;

    /**
     * `upload_max_filesize` or `post_max_size` against the upload limit of imports (`app.imports_max_size`). PHP reads
     * "M" as 1024 × 1024 bytes and the Symfony File constraint as 1000 × 1000 bytes; parsing both the PHP way asks
     * for a little more than the app needs. For `post_max_size`, 0 means no limit.
     */
    public static function uploadLimit(string $phpValue, string $required, bool $zeroIsUnlimited = false): DiagnosticStatus
    {
        $limit = self::bytes($phpValue);
        if ($zeroIsUnlimited && 0 === $limit) {
            return DiagnosticStatus::Ok;
        }

        return $limit >= self::bytes($required) ? DiagnosticStatus::Ok : DiagnosticStatus::Warning;
    }

    public static function debug(bool $debug, string $environment): DiagnosticStatus
    {
        if (!$debug) {
            return DiagnosticStatus::Ok;
        }

        return 'prod' === $environment ? DiagnosticStatus::Warning : DiagnosticStatus::Info;
    }

    /** OPcache only matters for web requests in production; the CLI usually runs without it. */
    public static function opcache(bool $enabled, string $environment): DiagnosticStatus
    {
        if ($enabled) {
            return DiagnosticStatus::Ok;
        }

        return 'prod' === $environment ? DiagnosticStatus::Warning : DiagnosticStatus::Info;
    }

    /** A missing extension from `require` is an error, one from `suggest` a warning. */
    public static function extension(bool $loaded, bool $required): DiagnosticStatus
    {
        if ($loaded) {
            return DiagnosticStatus::Ok;
        }

        return $required ? DiagnosticStatus::Error : DiagnosticStatus::Warning;
    }

    public static function clockSkew(float $seconds): DiagnosticStatus
    {
        return abs($seconds) > self::MAX_CLOCK_SKEW_SECONDS ? DiagnosticStatus::Warning : DiagnosticStatus::Ok;
    }

    public static function pendingMigrations(int $count): DiagnosticStatus
    {
        return 0 === $count ? DiagnosticStatus::Ok : DiagnosticStatus::Warning;
    }

    public static function schemaChanges(int $count): DiagnosticStatus
    {
        return 0 === $count ? DiagnosticStatus::Ok : DiagnosticStatus::Warning;
    }

    /** A directory that does not exist yet is created when it is first needed. */
    public static function directory(bool $exists, bool $writable): DiagnosticStatus
    {
        if (!$exists) {
            return DiagnosticStatus::Info;
        }

        return $writable ? DiagnosticStatus::Ok : DiagnosticStatus::Error;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);

        return ini_parse_quantity('' === $value ? '0' : $value);
    }
}
