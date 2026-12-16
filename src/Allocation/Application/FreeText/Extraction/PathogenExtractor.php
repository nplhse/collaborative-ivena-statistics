<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\Pathogen;

/**
 * Finds the pathogens of the positive list in a free text (ADR 054, rules in
 * docs/04-features/allocation/free-text-extraction.md).
 *
 * The text is split into parts of a sentence. A part with a negation (`kein`, `ohne`, `negativ`, `neg.`,
 * `Ausschluss`) is skipped as a whole; `V.a.` and `Z.n.` count as a mention. Terms of the exclusion list (HIV,
 * hepatitis) are removed before anything else and never stored. A word in an infection pattern (`Isolation wegen …`,
 * `Keim: …`, `… positiv`) that is on no list only sets the unknown-candidate flag.
 */
final class PathogenExtractor
{
    /**
     * Keywords per pathogen, as case-insensitive patterns on lower-case text. MRGN is handled separately because of
     * its class.
     *
     * @var array<string, string>
     */
    private const array KEYWORDS = [
        'covid' => 'covid(?:[\s-]*19)?|corona(?:virus)?|sars[\s-]*cov[\s-]*2?|cov',
        'influenza' => 'influenza',
        'rsv' => 'rsv',
        'mrsa' => 'mrsa',
        'vre' => 'vres?',
        'esbl' => 'esbl',
        'cdiff' => 'c\.?\s*diff(?:icile)?|clostridi(?:um|oides|en)(?:\s+difficile)?',
        'noro' => 'noro(?:virus|viren)?',
        'tbc' => 'tbc|tuberkulose',
        'pseudomonas' => 'pseudomonas',
        'scabies' => 'skabies|scabies|krätze|kraetze',
        'vzv' => 'vzv|varizellen|windpocken|zoster|gürtelrose|guertelrose',
        'strep_a' => 'scharlach|streptokokken\s+(?:der\s+)?(?:gruppe\s+)?a|strep\.?\s*a',
        'lice' => '(?:kopf|kleider)?l(?:ä|ae)use|pedikulose',
        'measles' => 'masern',
        'meningococci' => 'meningokokken',
        'pertussis' => 'pertussis|keuchhusten',
        'mpox' => 'mpox|affenpocken',
        'salmonella' => 'salmonell(?:en|a|ose)',
        'rotavirus' => 'rota(?:virus|viren)?',
        'adenovirus' => 'adeno(?:virus|viren)?',
        'legionella' => 'legionell(?:en|a|ose)',
        'ehec' => 'ehec',
    ];

    /** MRGN with an optional class in front (`3MRGN`, `4-MRGN`) or behind (`MRGN 3`). */
    private const string MRGN_REGEX = '/(?<![\p{L}\p{N}])(?:([34])\s*-?\s*)?mrgn(?:\s*-?\s*([34]))?(?![\p{L}\p{N}])/u';

    /** Exclusion list: never stored and never an unknown candidate. */
    private const string EXCLUDED_REGEX = '/(?<![\p{L}\p{N}])(?:hiv|aids|hepatitis\s*[a-e]?|hep\.?\s*[a-e]|hbv|hcv)(?![\p{L}\p{N}])/u';

    private const string NEGATION_REGEX = '/(?<![\p{L}])(?:kein|keine|keinen|keinem|keiner|ohne|negativ|negative|negativer|neg|ausschluss)(?![\p{L}])/u';

    /** Abbreviations whose dots do not end a part of a sentence. */
    private const array ABBREVIATIONS = [
        '/(?<![\p{L}])v\.\s*a\./u' => 'va ',
        '/(?<![\p{L}])z\.\s*n\./u' => 'zn ',
        '/(?<![\p{L}])neg\./u' => 'neg ',
        '/(?<![\p{L}])pos\./u' => 'pos ',
        '/(?<![\p{L}])c\.\s*diff/u' => 'cdiff',
        '/(?<![\p{L}])strep\.\s*a(?![\p{L}])/u' => 'strep a',
        '/(?<![\p{L}])hep\.\s*/u' => 'hep ',
    ];

    /** Separators between the parts of a sentence. */
    private const string PART_SEPARATOR_REGEX = '/[\n\r;,!?]+|\.(?=\s|$)/u';

    /** Infection patterns; the captured word is an unknown candidate when it is on no list. */
    private const array CANDIDATE_REGEXES = [
        '/(?<![\p{L}])isol\p{L}*\s+(?:wegen|bei|bzgl|aufgrund)\s+(\p{L}{3,})/u',
        '/(?<![\p{L}])(?:keim|keime|erreger)\s*:?\s+(\p{L}{3,})/u',
        '/(?<![\p{L}])(\p{L}{3,})\s*-?\s*(?:positiv|pos)(?![\p{L}])/u',
    ];

    /** Words in an infection pattern that never name a pathogen. */
    private const array CANDIDATE_STOP_WORDS = [
        'abstrich', 'antigen', 'befund', 'befunde', 'blutkultur', 'ist', 'labor', 'pat', 'patient', 'patientin', 'pcr',
        'schnelltest', 'sind', 'test', 'war', 'waren', 'wurde',
    ];

    public function extract(string $text): PathogenFindings
    {
        $found = [];
        $unknown = false;

        foreach ($this->parts($text) as $part) {
            if (1 === preg_match(self::NEGATION_REGEX, $part)) {
                continue;
            }

            $part = (string) preg_replace(self::EXCLUDED_REGEX, ' ', $part);
            $part = $this->takeMrgn($part, $found);

            foreach (self::KEYWORDS as $code => $pattern) {
                $regex = '/(?<![\p{L}\p{N}])(?:'.$pattern.')(?![\p{L}\p{N}])/u';
                if (1 === preg_match($regex, $part)) {
                    $found[$code] = true;
                    $part = (string) preg_replace($regex, ' ', $part);
                }
            }

            $unknown = $unknown || $this->hasCandidate($part);
        }

        $pathogens = array_values(array_filter(
            Pathogen::cases(),
            static fn (Pathogen $pathogen): bool => isset($found[$pathogen->value]),
        ));

        return new PathogenFindings($pathogens, $unknown);
    }

    /**
     * @return list<string>
     */
    private function parts(string $text): array
    {
        $text = mb_strtolower($text);
        $text = (string) preg_replace(array_keys(self::ABBREVIATIONS), array_values(self::ABBREVIATIONS), $text);

        return preg_split(self::PART_SEPARATOR_REGEX, $text) ?: [];
    }

    /**
     * Adds the MRGN codes of a part and removes their matches. A class makes it MRGN3 or MRGN4 only.
     *
     * @param array<string, true> $found
     */
    private function takeMrgn(string $part, array &$found): string
    {
        return (string) preg_replace_callback(self::MRGN_REGEX, static function (array $match) use (&$found): string {
            $class = '' !== ($match[1] ?? '') ? $match[1] : ($match[2] ?? '');
            $found[match ($class) {
                '3' => Pathogen::MRGN3->value,
                '4' => Pathogen::MRGN4->value,
                default => Pathogen::MRGN->value,
            }] = true;

            return ' ';
        }, $part);
    }

    private function hasCandidate(string $part): bool
    {
        foreach (self::CANDIDATE_REGEXES as $regex) {
            if (false === preg_match_all($regex, $part, $matches)) {
                continue;
            }

            foreach ($matches[1] as $word) {
                if (!\in_array($word, self::CANDIDATE_STOP_WORDS, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
