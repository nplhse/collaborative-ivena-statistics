<?php

declare(strict_types=1);

namespace App\Import\Infrastructure\Mapping;

use App\Import\Application\Contracts\RowToDtoMapperInterface;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\Mapping\DepartmentFromSpecialityFallback;
use App\Import\Application\Mapping\DispatchAreaNameNormalizer;
use App\Import\Application\Mapping\FlagsFromOtherColumns;

/**
 * Maps a normalized associative CSV row (snake_case keys produced by
 * SplCsvRowReader::rowsAssoc()) into an AllocationRowDTO. This class performs tolerant,
 * explicit normalization:
 *
 * - String extraction with trimming
 * - Date + time concatenation to "d.m.Y H:i"
 * - Gender normalization: "M" stays "M", "W" becomes "F"; any other value becomes "X"
 * - Boolean-like normalization for several flags (suffix "+/-", yes/no, 1/0, true/false)
 * - Transport type normalization: "Boden" becomes "G" (ground), "Luft" becomes "A" (air); known
 *   ambulance codes are mapped to "G"; anything unrecognized becomes null
 * - A missing department falls back to the most general department of the speciality
 *   ({@see DepartmentFromSpecialityFallback})
 * - Empty columns for physician and ventilation are derived from other columns
 *   ({@see FlagsFromOtherColumns}); a recorded value always wins
 *
 * Actual validity (required fields, ranges, choices, cross-field rules) is enforced by
 * the DTO's Symfony constraints.
 */
final readonly class AllocationRowMapper implements RowToDtoMapperInterface
{
    use AllocationRowNormalizationTrait;

    public function __construct(
        private DispatchAreaSourceResolver $dispatchAreaSourceResolver = new DispatchAreaSourceResolver(),
        private DispatchAreaNameNormalizer $dispatchAreaNameNormalizer = new DispatchAreaNameNormalizer(),
    ) {
    }

    /**
     * @param array<string,string> $row
     */
    #[\Override]
    public function mapAssoc(array $row): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();

        // Direct string fields
        $dto->hospital = self::getStringOrNull($row, 'krankenhaus_kurzname');

        $dispatchSource = $this->dispatchAreaSourceResolver->resolve($row);
        $dto->dispatchArea = $this->dispatchAreaNameNormalizer->normalize($dispatchSource->value);

        // Date fields
        $date_created = self::getStringOrNull($row, 'datum_erstellungsdatum');
        $time_created = self::getStringOrNull($row, 'uhrzeit_erstellungsdatum');
        $dto->createdAt = self::combineDateAndTime($date_created, $time_created);

        $date_arrival = self::getStringOrNull($row, 'datum_eintreffzeit');
        $time_arrival = self::getStringOrNull($row, 'uhrzeit_eintreffzeit');
        $dto->arrivalAt = self::combineDateAndTime($date_arrival, $time_arrival);

        // Normalized fields
        $transport = self::getStringOrNull($row, 'transportmittel');
        $dto->gender = self::normalizeGender(self::getStringOrNull($row, 'geschlecht'));
        $dto->age = self::normalizeAge(self::getStringOrNull($row, 'alter'));
        $dto->requiresResus = self::normalizeBoolean(self::getStringOrNull($row, 'schockraum') ?? 'false');
        $dto->requiresCathlab = self::normalizeBoolean(self::getStringOrNull($row, 'herzkatheter') ?? 'false');
        $cpr = self::getStringOrNull($row, 'reanimation');
        $dto->isCPR = self::normalizeBoolean($cpr ?? 'false');
        $dto->isCprDerivable = null === $cpr && FlagsFromOtherColumns::isVehicleType($transport);
        $ventilated = self::getStringOrNull($row, 'beatmet');
        $dto->isVentilated = null === $ventilated
            ? FlagsFromOtherColumns::isVentilated(self::getStringOrNull($row, 'breathing'))
            : self::normalizeBoolean($ventilated);
        $dto->isShock = self::normalizeBoolean(self::getStringOrNull($row, 'schock') ?? 'false');
        $dto->isPregnant = self::normalizeBoolean(self::getStringOrNull($row, 'schwanger') ?? 'false');
        $dto->isWorkAccident = self::normalizeBoolean(self::getStringOrNull($row, 'arbeits_wege_schulunfall') ?? 'false');
        $withPhysician = self::getStringOrNull($row, 'arztbegleitet');
        $dto->isWithPhysician = null === $withPhysician
            ? FlagsFromOtherColumns::isWithPhysician($transport)
            : self::normalizeBoolean($withPhysician);
        $dto->transportType = self::normalizeTransportType($transport);
        $dto->urgency = self::normalizeUrgencyFromPZC(self::getStringOrNull($row, 'pzc'));

        // Specialities
        $dto->speciality = self::getStringOrNull($row, 'fachgebiet');
        // #127: rows without a department get the most general department of their speciality, where there is one.
        $dto->department = self::getStringOrNull($row, 'fachbereich')
            ?? DepartmentFromSpecialityFallback::departmentFor($dto->speciality);
        $dto->departmentWasClosed = self::normalizeBoolean(self::getStringOrNull($row, 'fachbereich_war_abgemeldet') ?? 'false');

        // Other relations
        $dto->assignment = self::getStringOrNull($row, 'grund');
        $dto->occasion = self::getStringOrNull($row, 'anlass');
        $dto->secondaryTransport = self::getStringOrNull($row, 'sekundaeranlass');

        // Infections
        $dto->infection = self::normalizeInfection(self::getStringOrNull($row, 'ansteckungsfaehig'));

        // Indications
        $dto->indicationCode = self::normalizeCodeFromPZC(self::getStringOrNull($row, 'pzc'));
        $dto->indication = self::normalizeIndication(self::getStringOrNull($row, 'pzc_und_text'));
        $dto->secondaryIndicationCode = self::normalizeCodeFromPZC(self::getStringOrNull($row, 'neben_pzc'));
        $dto->secondaryIndication = self::getStringOrNull($row, 'neben_pzc_text');

        // Assessment
        $dto->assessmentAirway = self::normalizeAssessmentAirway(
            self::getStringOrNull($row, 'airway')
        );
        $dto->assessmentBreathing = self::normalizeAssessmentBreathing(
            self::getStringOrNull($row, 'breathing')
        );
        $dto->assessmentCirculation = self::normalizeAssessmentCirculation(
            self::getStringOrNull($row, 'circulation')
        );
        $dto->assessmentDisability = self::normalizeAssessmentDisability(
            self::getStringOrNull($row, 'disability')
        );

        $dto->caseId = self::getStringOrNull($row, 'enr');
        $dto->notes = self::getStringOrNull($row, 'freitext');

        return $dto;
    }
}
