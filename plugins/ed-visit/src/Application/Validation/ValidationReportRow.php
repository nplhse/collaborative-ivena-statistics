<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Validation;

use Cois\Plugin\EdVisit\Domain\Enum\ValidationStratum;

/**
 * @psalm-api Read by the validation templates.
 *
 * One line of the validation report (#1057): a stratum, for pairs one score band of it.
 *
 * Pairs: `positive` = correct, `negative` = wrong; the share is the observed share correct among the
 * decisive verdicts; `negativeOther` of the wrong ones had another visit linked instead, the rest
 * (`negativeNoPartner()`) had no partner. Unlinked cases: `positive` = missed, `negative` = no partner; the share is the
 * observed share missed. Unclear verdicts and open items stay out of the share.
 */
final readonly class ValidationReportRow
{
    /** Chart colours of the outcomes ({@see self::breakdown()}), shared by the donut and the bars of the sample page. */
    public const array OUTCOME_COLORS = [
        'correct' => '#2fb344',
        'wrong_other' => '#f76707',
        'wrong_no_partner' => '#d63939',
        'missed' => '#f59f00',
        'no_counterpart' => '#0ca678',
        'unclear' => '#4299e1',
        'open' => '#adb5bd',
    ];

    public function __construct(
        public ValidationStratum $stratum,
        public ?string $band,
        /** Cases of the stratum (band) in the period when the sample was drawn; null in combined reports. */
        public ?int $population,
        public int $sampled,
        public int $judged,
        public int $positive,
        public int $negative,
        public int $unclear,
        public ?ShareEstimate $share,
        /** Pairs: wrong with another visit linked instead; 0 for unlinked cases. */
        public int $negativeOther = 0,
    ) {
    }

    /** Pairs: wrong without another visit (no partner). */
    public function negativeNoPartner(): int
    {
        return $this->negative - $this->negativeOther;
    }

    public function open(): int
    {
        return $this->sampled - $this->judged;
    }

    /**
     * The sampled cases by outcome, for the chart of the sample page (#1402). Every case counts once: pairs as
     * correct, wrong with another visit, wrong without partner, unclear or open; unlinked cases as missed, without
     * counterpart, unclear or open.
     *
     * @return array{correct: int, wrong_other: int, wrong_no_partner: int, missed: int, no_counterpart: int, unclear: int, open: int}
     */
    public function breakdown(): array
    {
        $pair = $this->stratum->isPair();

        return [
            'correct' => $pair ? $this->positive : 0,
            'wrong_other' => $pair ? $this->negativeOther : 0,
            'wrong_no_partner' => $pair ? $this->negativeNoPartner() : 0,
            'missed' => $pair ? 0 : $this->positive,
            'no_counterpart' => $pair ? 0 : $this->negative,
            'unclear' => $this->unclear,
            'open' => $this->open(),
        ];
    }
}
