<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

/**
 * Finds the terms after a strong referral pattern in a free text (ADR 054, section 7): "aus" or "von", optionally an
 * article, then KH, Klinik, Klinikum or Krankenhaus, and up to three words. A town without such a pattern never
 * counts. The terms are normalised (lower case, no dots, single spaces); which hospital a term means is decided
 * elsewhere.
 */
final class ReferringTermExtractor
{
    public const int MAX_WORDS = 3;

    public const int MAX_LENGTH = 120;

    private const string PATTERN_REGEX = '/(?<!\p{L})(?:aus|von)\s+(?:(?:dem|der|den|d\.)\s*)?(?:kh|klinik|klinikum|krankenhaus)(?!\p{L})\.?([^\n\r,;:!?()\/]*)/u';

    /** A word of a term: letters, with hyphens inside. Anything else, a digit for example, ends the term. */
    private const string WORD_REGEX = '/^\p{L}+(?:-\p{L}+)*$/u';

    /** Words that end a term: prepositions, conjunctions and words of the transfer itself. */
    private const array STOP_WORDS = [
        'nach', 'zur', 'zum', 'zu', 'ins', 'in', 'im', 'mit', 'wegen', 'wg', 'bei', 'und', 'oder', 'über', 'ueber',
        'auf', 'als', 'da', 'weil', 'zwecks', 'per', 'für', 'fuer', 'wo', 'verlegt', 'verlegung', 'zuverlegt',
        'übernommen', 'uebernommen', 'kommend', 'sekundär', 'sekundaer', 'pat', 'patient', 'patientin',
    ];

    /**
     * @return list<string> unique terms in the order of the text
     */
    public function extract(string $text): array
    {
        if (false === preg_match_all(self::PATTERN_REGEX, mb_strtolower($text), $matches)) {
            return [];
        }

        $terms = [];
        foreach ($matches[1] as $tail) {
            $term = $this->term($tail);
            if (null !== $term && !\in_array($term, $terms, true)) {
                $terms[] = $term;
            }
        }

        return $terms;
    }

    private function term(string $tail): ?string
    {
        $tokens = preg_split('/[\s.]+/u', $tail, -1, \PREG_SPLIT_NO_EMPTY);
        $kept = [];
        foreach (false === $tokens ? [] : $tokens as $token) {
            $word = (string) preg_replace('/^[\-\'"„“”]+|[\-\'"„“”]+$/u', '', $token);
            if (1 !== preg_match(self::WORD_REGEX, $word) || \in_array($word, self::STOP_WORDS, true)) {
                break;
            }

            $kept[] = $word;
            if (self::MAX_WORDS === \count($kept)) {
                break;
            }
        }

        if ([] === $kept) {
            return null;
        }

        return mb_substr(implode(' ', $kept), 0, self::MAX_LENGTH);
    }
}
