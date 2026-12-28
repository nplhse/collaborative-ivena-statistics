<?php

declare(strict_types=1);

namespace App\Allocation\Application\Hospital\ShortName;

/**
 * Decides whether an IVENA short name clearly belongs to one catalog hospital (#2646, ADR 055).
 *
 * Names are compared as sets of words: lower case, umlauts and ß folded (ä, ae → a), punctuation removed. The score
 * is the Dice coefficient of the two word sets (1.0 = same words). A name is assigned when the most similar catalog
 * hospital scores at least MIN_SCORE, leads the second most similar by at least MIN_MARGIN, and the name was found
 * in that hospital's own files.
 */
final class ShortNameMatcher
{
    public const float MIN_SCORE = 0.5;

    public const float MIN_MARGIN = 0.2;

    /**
     * @param array<int, string> $catalogNames       hospital id => catalog name, all catalog hospitals
     * @param list<int>          $sightedInHospitals hospitals in whose stored files the name was found
     */
    public function match(string $shortName, array $catalogNames, array $sightedInHospitals): ShortNameMatch
    {
        $words = self::words($shortName);

        $bestId = null;
        $best = 0.0;
        $second = 0.0;
        foreach ($catalogNames as $hospitalId => $catalogName) {
            $score = $this->dice($words, self::words($catalogName));
            if ($score > $best) {
                $second = $best;
                $best = $score;
                $bestId = $hospitalId;
            } elseif ($score > $second) {
                $second = $score;
            }
        }

        $outcome = match (true) {
            null === $bestId || $best < self::MIN_SCORE => ShortNameMatchOutcome::NotSimilar,
            $best - $second < self::MIN_MARGIN => ShortNameMatchOutcome::Ambiguous,
            !\in_array($bestId, $sightedInHospitals, true) => ShortNameMatchOutcome::NotInOwnFiles,
            default => ShortNameMatchOutcome::Assigned,
        };

        return new ShortNameMatch($outcome, $bestId, $best, $second);
    }

    /**
     * @return list<string>
     */
    public static function words(string $name): array
    {
        $folded = mb_strtolower(trim($name), 'UTF-8');
        $folded = strtr($folded, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'ae' => 'a', 'oe' => 'o', 'ue' => 'u']);
        $folded = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $folded) ?? $folded;

        return array_values(array_unique(array_filter(explode(' ', $folded), static fn (string $word): bool => '' !== $word)));
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     */
    private function dice(array $a, array $b): float
    {
        if ([] === $a || [] === $b) {
            return 0.0;
        }

        return 2 * \count(array_intersect($a, $b)) / (\count($a) + \count($b));
    }
}
