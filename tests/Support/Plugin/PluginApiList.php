<?php

declare(strict_types=1);

namespace App\Tests\Support\Plugin;

/**
 * Reads a list of docs/02-architecture/plugin-api.md (ADR 057), so the page is the only copy of the plugin API that
 * the architecture tests check against.
 */
final class PluginApiList
{
    public const string DOCUMENT = '/docs/02-architecture/plugin-api.md';

    /**
     * The entries under the heading `### {$heading}`: every line that starts with `` - `name` ``, up to the next heading.
     *
     * @return list<string>
     */
    public static function entries(string $heading): array
    {
        $lines = file(\dirname(__DIR__, 3).self::DOCUMENT, \FILE_IGNORE_NEW_LINES);
        if (false === $lines) {
            throw new \RuntimeException('Cannot read '.self::DOCUMENT);
        }

        $start = array_search('### '.$heading, $lines, true);
        if (false === $start) {
            throw new \RuntimeException(\sprintf('%s has no heading "### %s".', self::DOCUMENT, $heading));
        }

        $entries = [];
        foreach (\array_slice($lines, $start + 1) as $line) {
            if (str_starts_with($line, '#')) {
                break;
            }
            if (1 === preg_match('/^- `([^`]+)`/', $line, $match)) {
                $entries[] = $match[1];
            }
        }

        return $entries;
    }
}
