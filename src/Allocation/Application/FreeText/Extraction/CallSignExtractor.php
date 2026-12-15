<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\VehiclePrefix;

/**
 * Finds EMS radio call signs in a free text (ADR 054, rules in docs/04-features/allocation/free-text-extraction.md).
 *
 * The number groups follow `FreeTextPatternCatalog::CALL_SIGN_REGEX` of the evaluation. The words in front of a
 * number are read backwards: vehicle prefixes (`RTW`), aid organisations (`DRK`, skipped) and one regional code
 * (`MTK`). Short (`WM 3-83`) and compact (`MB 382`) forms count only after a regional code.
 */
final class CallSignExtractor
{
    /**
     * Three groups (1–2, 1–3, 1–2 digits), the last one optional, separated by `-`, `/` or whitespace. Digits directly
     * before or after, also across one separator, rule a match out.
     */
    private const string GROUPS_REGEX = '/(?<![0-9])(?<![0-9][-\/ ])([0-9]{1,2})(?:\s*[-\/]\s*|\s+)([0-9]{1,3})'
        .'(?:(?:\s*[-\/]\s*|\s+)([0-9]{1,2}))?(?!\s*[-\/]?\s*[0-9])/u';

    /** Compact form: three or four digits without separator. */
    private const string COMPACT_REGEX = '/(?<![0-9])(?<![0-9][-\/.,: ])([0-9]{3,4})(?![0-9]|\s*[-\/.,:]\s*[0-9])/u';

    /** The last word before a position, with the separators between it and the position. */
    private const string PREVIOUS_WORD_REGEX = '/(\p{L}+)[\s:.\-]*$/u';

    /** Words read backwards before a number at most. */
    private const int MAX_WORDS = 4;

    /** @var array<string, VehiclePrefix> */
    private const array VEHICLE_PREFIXES = [
        'RTW' => VehiclePrefix::RTW,
        'NEF' => VehiclePrefix::NEF,
        'KTW' => VehiclePrefix::KTW,
        'NKTW' => VehiclePrefix::NKTW,
        'NAW' => VehiclePrefix::NAW,
        'ITW' => VehiclePrefix::ITW,
        'RTH' => VehiclePrefix::RTH,
        'CHRISTOPH' => VehiclePrefix::RTH,
        'FLORIAN' => VehiclePrefix::FLORIAN,
    ];

    /** Aid organisations written in front of the regional code. They are skipped and not stored. */
    private const array ORGANISATIONS = ['AK', 'ASB', 'BRK', 'DRK', 'FL', 'JO', 'JUH', 'MHD', 'RK', 'SA', 'SAMA'];

    /** Words of two to four letters that are never a regional code. */
    private const array STOP_WORDS = [
        'ALLE', 'AM', 'AN', 'AUS', 'BEI', 'BZW', 'CA', 'DAS', 'DER', 'DIE', 'IM', 'IN', 'KH', 'MIT', 'NA', 'NACH', 'NR',
        'ODER', 'PAT', 'RR', 'SPO', 'TEAM', 'TEL', 'UM', 'UND', 'VON', 'VOR', 'ZUM', 'ZUR',
    ];

    /**
     * @return list<CallSignOccurrence>
     */
    public function extract(string $text): array
    {
        $candidates = [];

        foreach ($this->matches(self::GROUPS_REGEX, $text) as [$offset, $length, $groups]) {
            $candidates[$offset] = [$offset, $length, $groups];
        }

        foreach ($this->matches(self::COMPACT_REGEX, $text) as [$offset, $length, $groups]) {
            if (!$this->overlaps($offset, $length, $candidates)) {
                $candidates[$offset] = [$offset, $length, $groups];
            }
        }

        ksort($candidates);

        $occurrences = [];
        foreach ($candidates as [$offset, , $groups]) {
            $occurrence = $this->occurrence(substr($text, 0, $offset), $groups, \count($occurrences));
            if ($occurrence instanceof CallSignOccurrence) {
                $occurrences[] = $occurrence;
            }
        }

        return $occurrences;
    }

    /**
     * @param non-empty-list<string> $groups the digit groups of the match
     */
    private function occurrence(string $before, array $groups, int $position): ?CallSignOccurrence
    {
        $form = match (\count($groups)) {
            3 => CallSignForm::FULL,
            2 => CallSignForm::SHORT,
            default => CallSignForm::COMPACT,
        };

        if ($this->isDateLike($groups)) {
            return null;
        }

        $prefix = null;
        $code = null;
        $glued = '' !== $before && 1 === preg_match('/\p{L}$/u', $before);

        for ($read = 0; $read < self::MAX_WORDS; ++$read) {
            $previous = $this->previousWord($before);
            if (null === $previous) {
                break;
            }
            [$word, $rest] = $previous;
            $upper = mb_strtoupper($word);

            if (0 === $read && $glued && \in_array($upper, self::STOP_WORDS, true)) {
                // Digits glued to an ordinary word, such as a measurement (`SpO2 88/90`), are no call sign.
                return null;
            }

            if (isset(self::VEHICLE_PREFIXES[$upper])) {
                $prefix ??= self::VEHICLE_PREFIXES[$upper];
            } elseif (\in_array($upper, self::ORGANISATIONS, true)) {
                // skipped
            } elseif (null === $code && $this->isRegionCode($upper)) {
                $code = $upper;
            } elseif (null !== ($afterFlorian = $this->beforeFlorian($rest))) {
                // `Florian <place>`: the place is the radio name of the service, not a regional code.
                $prefix ??= VehiclePrefix::FLORIAN;
                $rest = $afterFlorian;
            } else {
                break;
            }

            $before = $rest;
        }

        if (CallSignForm::FULL !== $form && null === $code) {
            return null;
        }

        $callSign = CallSignForm::COMPACT === $form
            ? $groups[0]
            : implode('-', array_map(static fn (string $group): string => (string) (int) $group, $groups));

        return new CallSignOccurrence($code, $callSign, $form, $prefix, $position);
    }

    /**
     * The text before the place word(s) of `Florian <place>` or `Florian <place> <place>`, when `$rest` ends with
     * `Florian` or `Florian <place>`.
     */
    private function beforeFlorian(string $rest): ?string
    {
        for ($read = 0; $read < 2; ++$read) {
            $previous = $this->previousWord($rest);
            if (null === $previous) {
                return null;
            }
            [$word, $rest] = $previous;
            if ('FLORIAN' === mb_strtoupper($word)) {
                return $rest;
            }
        }

        return null;
    }

    private function isRegionCode(string $upper): bool
    {
        $length = mb_strlen($upper);

        return $length >= 2 && $length <= 4 && !\in_array($upper, self::STOP_WORDS, true);
    }

    /**
     * A date with slashes or dashes, such as `12/03/80`, or `12/03` in the short form. Its middle group would be a
     * month, which is never a vehicle type.
     *
     * @param list<string> $groups
     */
    private function isDateLike(array $groups): bool
    {
        if (\count($groups) < 2) {
            return false;
        }

        $day = (int) $groups[0];
        $month = (int) $groups[1];
        $isDayAndMonth = $day >= 1 && $day <= 31 && $month >= 1 && $month <= 12;

        if (2 === \count($groups)) {
            return $isDayAndMonth;
        }

        return $isDayAndMonth && 2 === \strlen($groups[2]);
    }

    /**
     * @return array{0: string, 1: string}|null the word and the text before it
     */
    private function previousWord(string $before): ?array
    {
        if (1 !== preg_match(self::PREVIOUS_WORD_REGEX, $before, $match)) {
            return null;
        }

        return [$match[1], substr($before, 0, \strlen($before) - \strlen($match[0]))];
    }

    /**
     * @param non-empty-string $regex
     *
     * @return list<array{0: int, 1: int, 2: non-empty-list<string>}> byte offset, byte length and digit groups of each match
     */
    private function matches(string $regex, string $text): array
    {
        if (false === preg_match_all($regex, $text, $found, \PREG_SET_ORDER | \PREG_OFFSET_CAPTURE | \PREG_UNMATCHED_AS_NULL)) {
            return [];
        }

        $matches = [];
        foreach ($found as $match) {
            $groups = [];
            for ($index = 1; $index < \count($match); ++$index) {
                if (null !== $match[$index][0]) {
                    $groups[] = $match[$index][0];
                }
            }
            if ([] === $groups) {
                continue;
            }
            $matches[] = [$match[0][1], \strlen((string) $match[0][0]), $groups];
        }

        return $matches;
    }

    /**
     * @param array<int, array{0: int, 1: int, 2: non-empty-list<string>}> $candidates
     */
    private function overlaps(int $offset, int $length, array $candidates): bool
    {
        foreach ($candidates as [$start, $candidateLength]) {
            if ($offset < $start + $candidateLength && $start < $offset + $length) {
                return true;
            }
        }

        return false;
    }
}
