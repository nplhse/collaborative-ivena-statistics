<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

/**
 * Reads the facts of the positive list from one IVENA free text (ADR 054). Nothing outside the positive list leaves
 * this class.
 */
final readonly class FreeTextFactExtractor
{
    /**
     * Version of the extraction rules. Raise it with every rule change, so that the backfill extracts the stored
     * allocations again.
     */
    public const int VERSION = 3;

    public function __construct(
        private CallSignExtractor $callSignExtractor = new CallSignExtractor(),
        private PathogenExtractor $pathogenExtractor = new PathogenExtractor(),
        private ReferringTermExtractor $referringTermExtractor = new ReferringTermExtractor(),
    ) {
    }

    /**
     * Null for a missing or blank free text; nothing is extracted from it.
     */
    public function extract(?string $text): ?FreeTextFacts
    {
        if (null === $text || '' === trim($text)) {
            return null;
        }

        $pathogens = $this->pathogenExtractor->extract($text);

        return new FreeTextFacts(
            $this->callSignExtractor->extract($text),
            $pathogens->pathogens,
            $pathogens->unknownCandidate,
            $this->referringTermExtractor->extract($text),
        );
    }
}
