<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Application\Contracts\FreeTextNotesReaderInterface;

/**
 * Dry run of the extraction over all stored free texts (ADR 054): counts what would be extracted, writes nothing.
 */
final readonly class FreeTextExtractionPreview
{
    public function __construct(
        private FreeTextNotesReaderInterface $reader,
        private FreeTextFactExtractor $extractor,
    ) {
    }

    public function run(): FreeTextExtractionSummary
    {
        $summary = new FreeTextExtractionSummary();

        foreach ($this->reader->filledNotes() as $text) {
            $facts = $this->extractor->extract($text);
            if ($facts instanceof FreeTextFacts) {
                $summary->add($facts);
            }
        }

        return $summary;
    }
}
