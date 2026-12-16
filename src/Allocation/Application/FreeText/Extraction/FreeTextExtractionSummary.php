<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\Pathogen;
use App\Allocation\Domain\Enum\VehicleType;

/**
 * Counts of a dry run of the extraction (ADR 054). It holds counts only, never text or call signs.
 */
final class FreeTextExtractionSummary
{
    /** Regional codes with at least this many occurrences are counted as frequent. */
    public const int FREQUENT_CODE_MIN = 10;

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

    public function distinctRegionCodes(): int
    {
        return \count($this->byRegionCode);
    }

    public function frequentRegionCodes(): int
    {
        return \count(array_filter($this->byRegionCode, static fn (int $count): bool => $count >= self::FREQUENT_CODE_MIN));
    }
}
