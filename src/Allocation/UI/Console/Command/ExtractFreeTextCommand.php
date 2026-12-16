<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionPreview;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionSummary;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Extraction of the positive-list facts from the IVENA free text (ADR 054). Without `--apply` a dry run over every
 * stored free text that writes nothing; with `--apply` the backfill of the allocations that were never extracted or
 * with an older extractor version. Both print counts only, never text, call signs or regional codes.
 */
#[AsCommand(
    name: 'app:allocation:extract-free-text',
    description: 'Extract call signs, pathogens and referring hospital terms from the stored free texts (ADR 054). Without --apply a dry run over all free texts that writes nothing; with --apply the backfill of allocations not yet extracted with the current version. Counts only.',
)]
final readonly class ExtractFreeTextCommand
{
    public function __construct(
        private FreeTextExtractionPreview $preview,
        private FreeTextExtractionBackfill $backfill,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Write the vehicles of allocations not yet extracted with the current version')]
        bool $apply = false,
    ): int {
        if ($apply) {
            ['summary' => $summary, 'created_vehicles' => $createdVehicles, 'created_referring_terms' => $createdTerms] = $this->backfill->run();
            $io->title(\sprintf('Free-text extraction, backfill (extractor version %d)', FreeTextFactExtractor::VERSION));
        } else {
            $summary = $this->preview->run();
            $createdVehicles = null;
            $createdTerms = 0;
            $io->title(\sprintf('Free-text extraction, dry run (extractor version %d)', FreeTextFactExtractor::VERSION));
        }

        $io->table(['Count', 'Value'], [
            [$apply ? 'Allocations extracted' : 'Allocations with a filled free text', $summary->filledTexts],
            ['… with at least one call sign', $this->withShare($summary->textsWithCallSign, $summary->filledTexts)],
            ['… with two or more call signs', $this->withShare($summary->textsWithSeveralCallSigns, $summary->filledTexts)],
            ['Call sign occurrences', $summary->occurrences],
            ['… with a regional code', $this->withShare($summary->occurrencesWithRegionCode, $summary->occurrences)],
            ['Distinct regional codes', $summary->distinctRegionCodes()],
            [\sprintf('… with at least %d occurrences', FreeTextExtractionSummary::FREQUENT_CODE_MIN), $summary->frequentRegionCodes()],
            ['Allocations with at least one pathogen', $this->withShare($summary->textsWithPathogen, $summary->filledTexts)],
            ['Allocations with a possible unknown pathogen', $this->withShare($summary->textsWithUnknownPathogen, $summary->filledTexts)],
            ['Allocations with a referring hospital term', $this->withShare($summary->textsWithReferringTerm, $summary->filledTexts)],
            ...($apply ? [['… with a referring hospital candidate', $this->withShare($summary->allocationsWithReferringCandidate, $summary->textsWithReferringTerm)]] : []),
        ]);

        $io->table(['Form', 'Occurrences'], $this->rows($summary->byForm));
        $io->table(['Proposed type', 'Occurrences'], $this->rows($summary->byProposedType));
        $io->table(['Pathogen', 'Allocations'], $this->rows($summary->byPathogen));
        if ($apply) {
            $io->table(['Referring term resolved by', 'Links'], $this->rows($summary->byReferringResolution));
        }

        if (null === $createdVehicles) {
            $io->note('Nothing was written. Run with --apply to store the facts.');
        } else {
            $io->success(\sprintf(
                'Stored the free-text facts of %d allocations; %d new vehicle spellings, %d new referring terms.',
                $summary->filledTexts,
                $createdVehicles,
                $createdTerms,
            ));
        }

        return Command::SUCCESS;
    }

    private function withShare(int $count, int $total): string
    {
        if (0 === $total) {
            return (string) $count;
        }

        return \sprintf('%d (%.1f %%)', $count, 100 * $count / $total);
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<array{string, int}>
     */
    private function rows(array $counts): array
    {
        $rows = [];
        foreach ($counts as $key => $count) {
            $rows[] = [$key, $count];
        }

        return $rows;
    }
}
