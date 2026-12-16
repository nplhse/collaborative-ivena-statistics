<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Referring\ReferringStrategyResult;
use App\Allocation\Domain\Enum\Pathogen;
use App\Allocation\Domain\Enum\ReferringResolution;
use App\Allocation\Domain\Enum\VehicleType;

/**
 * Counts of a dry run of the extraction (ADR 054). It holds counts only, never text or call signs.
 */
final class FreeTextExtractionSummary
{
    /** Regional codes with at least this many occurrences are counted as frequent. */
    public const int FREQUENT_CODE_MIN = 10;

    /** Key of `byReferringResolution` for links without a hospital. */
    public const string UNRESOLVED = 'unresolved';

    public int $filledTexts = 0;

    public int $textsWithCallSign = 0;

    public int $textsWithSeveralCallSigns = 0;

    public int $occurrences = 0;

    public int $occurrencesWithRegionCode = 0;

    /** @var array<string, int> occurrences by form */
    public array $byForm = [];

    /** @var array<string, int> occurrences by proposed vehicle type */
    public array $byProposedType = [];

    public int $textsWithPathogen = 0;

    /** Texts whose infection pattern names something on no list. */
    public int $textsWithUnknownPathogen = 0;

    /** @var array<string, int> texts by pathogen code */
    public array $byPathogen = [];

    public int $textsWithReferringTerm = 0;

    /** Allocations whose resolved terms all point to one hospital; counted by the backfill only. */
    public int $allocationsWithReferringCandidate = 0;

    /** @var array<string, int> referring term links by the strategy that resolved them; counted by the backfill only */
    public array $byReferringResolution = [];

    /** @var array<string, int> occurrences by regional code; kept in memory only, never printed */
    private array $byRegionCode = [];

    public function __construct()
    {
        foreach (CallSignForm::cases() as $form) {
            $this->byForm[$form->value] = 0;
        }
        foreach (VehicleType::cases() as $type) {
            $this->byProposedType[$type->value] = 0;
        }

        foreach (Pathogen::cases() as $pathogen) {
            $this->byPathogen[$pathogen->value] = 0;
        }

        foreach (ReferringResolution::cases() as $resolution) {
            $this->byReferringResolution[$resolution->value] = 0;
        }
        $this->byReferringResolution[self::UNRESOLVED] = 0;
    }

    public function add(FreeTextFacts $facts): void
    {
        ++$this->filledTexts;

        $count = \count($facts->callSigns);
        if ($count > 0) {
            ++$this->textsWithCallSign;
        }
        if ($count > 1) {
            ++$this->textsWithSeveralCallSigns;
        }

        if ([] !== $facts->pathogens) {
            ++$this->textsWithPathogen;
        }

        if ([] !== $facts->referringTerms) {
            ++$this->textsWithReferringTerm;
        }

        if ($facts->unknownPathogen) {
            ++$this->textsWithUnknownPathogen;
        }

        foreach ($facts->pathogens as $pathogen) {
            ++$this->byPathogen[$pathogen->value];
        }

        foreach ($facts->callSigns as $occurrence) {
            ++$this->occurrences;
            ++$this->byForm[$occurrence->form->value];
            ++$this->byProposedType[VehicleTypeRule::propose($occurrence)->value];

            if (null !== $occurrence->regionCode) {
                ++$this->occurrencesWithRegionCode;
                $this->byRegionCode[$occurrence->regionCode] = ($this->byRegionCode[$occurrence->regionCode] ?? 0) + 1;
            }
        }
    }

    /**
     * Counts the resolved links of one allocation and whether they make a candidate.
     *
     * @param list<ReferringStrategyResult|null> $results one per link
     */
    public function addReferringResults(array $results): void
    {
        $hospitals = [];
        foreach ($results as $result) {
            ++$this->byReferringResolution[null === $result ? self::UNRESOLVED : $result->resolvedBy->value];
            if (null !== $result?->hospitalId) {
                $hospitals[$result->hospitalId] = true;
            }
        }

        if (1 === \count($hospitals)) {
            ++$this->allocationsWithReferringCandidate;
        }
    }

    public function distinctRegionCodes(): int
    {
        return \count($this->byRegionCode);
    }

    public function frequentRegionCodes(): int
    {
        return \count(array_filter($this->byRegionCode, static fn (int $count): bool => $count >= self::FREQUENT_CODE_MIN));
    }
}
