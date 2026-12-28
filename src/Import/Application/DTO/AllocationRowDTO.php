<?php

declare(strict_types=1);

namespace App\Import\Application\DTO;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * An arrival before the allocation time is accepted (#1980): the allocation is imported, its transport time counts as
 * missing in the statistics (#1787). MCI rows accept it as well (`MciCaseRowDTO`).
 */
final class AllocationRowDTO
{
    #[Assert\NotBlank]
    public ?string $dispatchArea = null;

    #[Assert\NotBlank]
    public ?string $hospital = null;

    #[Assert\NotBlank]
    #[Assert\DateTime(format: 'd.m.Y H:i')]
    public ?string $createdAt = null;

    #[Assert\NotBlank]
    #[Assert\DateTime(format: 'd.m.Y H:i')]
    public ?string $arrivalAt = null;

    #[Assert\NotNull]
    #[Assert\Choice(choices: ['M', 'F', 'X'])]
    public ?string $gender = null;

    /** 0 = infants under one year (#127). */
    #[Assert\NotNull]
    #[Assert\Type('integer')]
    #[Assert\Range(min: 0, max: 99)]
    public ?int $age = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $requiresResus = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $requiresCathlab = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isCPR = null;

    /** The export does not record CPR, so the normalized indication decides (AllocationCprFromIndicationResolver). */
    public bool $isCprDerivable = false;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isVentilated = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isShock = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isPregnant = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isWorkAccident = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $isWithPhysician = null;

    #[Assert\Choice(choices: ['G', 'A'], message: 'Unknown transport')]
    public ?string $transportType = null;

    #[Assert\NotNull(message: 'import.reject.pzc_missing')]
    #[Assert\Type('integer')]
    #[Assert\Range(min: 1, max: 3)]
    public ?int $urgency = null;

    #[Assert\NotBlank]
    public ?string $speciality = null;

    #[Assert\NotBlank(message: 'import.reject.department_missing')]
    public ?string $department = null;

    #[Assert\NotNull]
    #[Assert\Type('bool')]
    public ?bool $departmentWasClosed = null;

    #[Assert\NotBlank]
    public ?string $assignment = null;

    public ?string $occasion = null;

    public ?string $secondaryTransport = null;

    public ?string $infection = null;

    #[Assert\NotNull(message: 'import.reject.pzc_missing')]
    #[Assert\Type('integer')]
    #[Assert\Range(min: 100, max: 999)]
    public ?int $indicationCode = null;

    #[Assert\NotBlank(message: 'import.reject.indication_missing')]
    public ?string $indication = null;

    /** Optional; linked only when both code and text are present (see IndicationCreationStrategy). */
    #[Assert\Type('integer')]
    #[Assert\Range(min: 100, max: 999)]
    public ?int $secondaryIndicationCode = null;

    public ?string $secondaryIndication = null;

    public ?string $assessmentAirway = null;

    public ?string $assessmentBreathing = null;

    public ?string $assessmentCirculation = null;

    public ?string $assessmentDisability = null;

    public ?string $caseId = null;

    #[Assert\Length(max: 255)]
    public ?string $notes = null;
}
