<?php

declare(strict_types=1);

namespace App\Allocation\UI\Console\Command;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionPreview;
use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionSummary;
use App\Allocation\Application\FreeText\Extraction\FreeTextFactExtractor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Extraction of the positive-list facts from the IVENA free text (ADR 054). This version is the dry run only: it
 * prints counts, never text or call signs, and writes nothing. Writing the facts (`--apply`) follows with their
 * storage (#2557).
 */
#[AsCommand(
    name: 'app:allocation:extract-free-text',
    description: 'Dry run of the free-text extraction (ADR 054): count the call signs that would be extracted from the stored free texts. Counts only, writes nothing.',
)]
final readonly class ExtractFreeTextCommand
{
    public function __construct(
        private FreeTextExtractionPreview $preview,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $summary = $this->preview->run();

        $io->title(\sprintf('Free-text extraction, dry run (extractor version %d)', FreeTextFactExtractor::VERSION));

        $io->table(['Count', 'Value'], [
            ['Allocations with a filled free text', $summary->filledTexts],
            ['… with at least one call sign', $this->withShare($summary->textsWithCallSign, $summary->filledTexts)],
            ['… with two or more call signs', $this->withShare($summary->textsWithSeveralCallSigns, $summary->filledTexts)],
            ['Call sign occurrences', $summary->occurrences],
            ['… with a regional code', $this->withShare($summary->occurrencesWithRegionCode, $summary->occurrences)],
            ['Distinct regional codes', $summary->distinctRegionCodes()],
            [\sprintf('… with at least %d occurrences', FreeTextExtractionSummary::FREQUENT_CODE_MIN), $summary->frequentRegionCodes()],
        ]);

        $io->table(['Form', 'Occurrences'], $this->rows($summary->byForm));
        $io->table(['Proposed type', 'Occurrences'], $this->rows($summary->byProposedType));

        $io->note('Nothing was written. Storing the facts follows in a later step of #2557.');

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
