<?php

declare(strict_types=1);

namespace App\Import\Application\ShortName;

/**
 * Suggests the name of an import created from another import's file for a different hospital (#2647): parts of the
 * name that stand for the source hospital are replaced by the target hospital's, longest first and ignoring case.
 * A name without such a part stays as it is.
 */
final class ImportNameSuggestion
{
    /**
     * @param array<string, string> $replacements text of the source hospital => text of the target hospital
     */
    public static function suggest(string $sourceName, array $replacements): string
    {
        $replacements = array_filter(
            $replacements,
            static fn (string $to, string $from): bool => '' !== trim($from) && '' !== trim($to),
            ARRAY_FILTER_USE_BOTH,
        );
        if ([] === $replacements) {
            return $sourceName;
        }

        uksort($replacements, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/'.implode('|', array_map(static fn (string $from): string => preg_quote(trim($from), '/'), array_keys($replacements))).'/iu';
        $byLowercase = [];
        foreach ($replacements as $from => $to) {
            $byLowercase[mb_strtolower(trim($from))] ??= trim($to);
        }

        return (string) preg_replace_callback(
            $pattern,
            static fn (array $match): string => $byLowercase[mb_strtolower($match[0])] ?? $match[0],
            $sourceName,
        );
    }
}
