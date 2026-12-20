<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Application\Matching;

use App\Encounter\Domain\Enum\Gender;
use Cois\Plugin\EdVisit\Domain\Enum\AnchorSource;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalMode;
use Cois\Plugin\EdVisit\Domain\Enum\ArrivalRoute;

/**
 * The fields of an ED visit the matcher compares (ADR 030). MTS category, MTS indicator and the admitting
 * department are deliberately absent: later analyses compare them with IVENA. The MTS diagram is read only for the
 * plausibility bonus of pass 2 (matcher 1.2.0, ADR 033), which records per pair whether it decided the link.
 */
final readonly class MatchingEncounter
{
    public function __construct(
        public int $id,
        /** ED admission, otherwise the first assessment contact (see $anchorSource). */
        public \DateTimeImmutable $anchorAt,
        public AnchorSource $anchorSource,
        public Gender $gender,
        public int $age,
        public ?ArrivalMode $arrivalMode,
        public ArrivalRoute $arrivalRoute,
        /** true = documented, null = not documented */
        public ?bool $workAccident,
        /** MTS diagram code of the initial triage as stored (may be an alias), null when not documented. */
        public ?string $mtsDiagram = null,
    ) {
    }

    /**
     * The age to compare with an IVENA allocation: IVENA records at most 99, the ED visit keeps older ages as the
     * source documents them (#1981), so a visit of a 103-year-old compares as 99.
     */
    public function ivenaComparableAge(): int
    {
        return min($this->age, 99);
    }

    /**
     * Matching anchor of ADR 030: the documented ED admission first, the first assessment contact as
     * marked substitute. (The fingerprint anchor of ADR 029 uses the opposite order.).
     *
     * @return array{0: \DateTimeImmutable, 1: AnchorSource}|null
     */
    public static function anchorOf(?\DateTimeImmutable $edAdmissionAt, ?\DateTimeImmutable $firstAssessmentContactAt): ?array
    {
        if ($edAdmissionAt instanceof \DateTimeImmutable) {
            return [$edAdmissionAt, AnchorSource::Admission];
        }

        if ($firstAssessmentContactAt instanceof \DateTimeImmutable) {
            return [$firstAssessmentContactAt, AnchorSource::Assessment];
        }

        return null;
    }
}
