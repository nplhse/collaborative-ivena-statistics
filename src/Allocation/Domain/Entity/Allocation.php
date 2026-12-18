<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Infrastructure\Repository\AllocationRepository;
use App\Import\Domain\Entity\Import;
use App\Shared\Domain\Traits\HasRequiredPublicId;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: AllocationRepository::class)]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(name: 'idx_allocation_age_id', columns: ['age', 'id'])]
#[ORM\Index(name: 'idx_allocation_arrival_at_id', columns: ['arrival_at', 'id'])]
#[ORM\Index(name: 'idx_allocation_case_id_hash', columns: ['case_id_hash'])]
#[ORM\Index(name: 'idx_allocation_created_at', columns: ['created_at'])]
#[ORM\Index(name: 'idx_allocation_import_age_id', columns: ['import_id', 'age', 'id'])]
#[ORM\Index(name: 'idx_allocation_import_arrival_at_id', columns: ['import_id', 'arrival_at', 'id'])]
#[ORM\Index(name: 'idx_allocation_secondary_indication_normalized', columns: ['secondary_indication_normalized_id'])]
#[ORM\Index(name: 'idx_allocation_secondary_indication_raw', columns: ['secondary_indication_raw_id'])]
#[ORM\Index(name: 'idx_allocation_secondary_transport', columns: ['secondary_transport_id'])]
class Allocation
{
    use HasRequiredPublicId;
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Hospital $hospital = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?DispatchArea $dispatchArea = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?State $state = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Import $import = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $arrivalAt = null;

    #[ORM\Column(enumType: AllocationGender::class)]
    private ?AllocationGender $gender = null;

    #[ORM\Column]
    private ?int $age = null;

    #[ORM\Column]
    private ?bool $requiresResus = null;

    #[ORM\Column]
    private ?bool $requiresCathlab = null;

    #[ORM\Column]
    private ?bool $isCPR = null;

    #[ORM\Column]
    private ?bool $isVentilated = null;

    #[ORM\Column]
    private ?bool $isShock = null;

    #[ORM\Column]
    private ?bool $isPregnant = null;

    #[ORM\Column(options: ['default' => false])]
    private ?bool $isWorkAccident = null;

    #[ORM\Column]
    private ?bool $isWithPhysician = null;

    #[ORM\Column(nullable: true, enumType: AllocationTransportType::class)]
    private ?AllocationTransportType $transportType = null;

    #[ORM\Column(enumType: AllocationUrgency::class)]
    private ?AllocationUrgency $urgency = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Speciality $speciality = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Department $department = null;

    #[ORM\Column]
    private ?bool $departmentWasClosed = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Occasion $occasion = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Assignment $assignment = null;

    #[ORM\ManyToOne]
    private ?Infection $infection = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?SecondaryTransport $secondaryTransport = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?IndicationRaw $indicationRaw = null;

    #[ORM\ManyToOne]
    private ?IndicationNormalized $indicationNormalized = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?IndicationRaw $secondaryIndicationRaw = null;

    #[ORM\ManyToOne]
    private ?IndicationNormalized $secondaryIndicationNormalized = null;

    #[ORM\OneToOne(Assessment::class, cascade: ['persist', 'remove'])]
    private ?Assessment $assessment = null;

    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::BINARY, length: 32, nullable: true)]
    private ?string $caseIdHash = null;

    #[Audit\AuditIgnore]
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $notes = null;

    /** Version of the free-text extractor that read this allocation (ADR 054); null without a filled free text. */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $freeTextExtractorVersion = null;

    /**
     * Pathogen codes named in the free text (ADR 054); null when not extracted, empty when extracted without a match.
     *
     * @var list<string>|null
     */
    #[Audit\AuditIgnore]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $freeTextPathogens = null;

    /** Whether an infection pattern of the free text names something on no list (ADR 054); null when not extracted. */
    #[Audit\AuditIgnore]
    #[ORM\Column(nullable: true)]
    private ?bool $freeTextUnknownPathogen = null;

    /** @var Collection<int, AllocationVehicle> vehicles named in the free text, in their order (ADR 054) */
    #[ORM\OneToMany(targetEntity: AllocationVehicle::class, mappedBy: 'allocation', cascade: ['persist'], fetch: 'EXTRA_LAZY')]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $vehicles;

    /** @var Collection<int, AllocationReferringTerm> referring hospital terms named in the free text (ADR 054) */
    #[ORM\OneToMany(targetEntity: AllocationReferringTerm::class, mappedBy: 'allocation', cascade: ['persist'], fetch: 'EXTRA_LAZY')]
    private Collection $referringTerms;

    public function __construct()
    {
        $this->vehicles = new ArrayCollection();
        $this->referringTerms = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospital(): ?Hospital
    {
        return $this->hospital;
    }

    public function setHospital(?Hospital $hospital): static
    {
        $this->hospital = $hospital;

        return $this;
    }

    public function getDispatchArea(): ?DispatchArea
    {
        return $this->dispatchArea;
    }

    public function setDispatchArea(?DispatchArea $dispatchArea): static
    {
        $this->dispatchArea = $dispatchArea;

        return $this;
    }

    public function getState(): ?State
    {
        return $this->state;
    }

    public function setState(?State $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getImport(): ?Import
    {
        return $this->import;
    }

    public function setImport(?Import $import): static
    {
        $this->import = $import;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): static
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getArrivalAt(): ?\DateTimeImmutable
    {
        return $this->arrivalAt;
    }

    /**
     * The arrival may lie before the allocation time, e.g. when the allocation is entered after the patient arrived
     * (#1980). Such an allocation has no valid transport time (#1787).
     */
    public function setArrivalAt(\DateTimeImmutable $arrivalAt): static
    {
        $this->arrivalAt = $arrivalAt;

        return $this;
    }

    public function getGender(): ?AllocationGender
    {
        return $this->gender;
    }

    public function setGender(AllocationGender $gender): static
    {
        $this->gender = $gender;

        return $this;
    }

    public function getAge(): ?int
    {
        return $this->age;
    }

    public function setAge(int $age): static
    {
        if ($age < 0 || $age > 99) {
            throw new \InvalidArgumentException('Age is out of range');
        }

        $this->age = $age;

        return $this;
    }

    public function isRequiresResus(): ?bool
    {
        return $this->requiresResus;
    }

    public function setRequiresResus(bool $requiresResus): static
    {
        $this->requiresResus = $requiresResus;

        return $this;
    }

    public function isRequiresCathlab(): ?bool
    {
        return $this->requiresCathlab;
    }

    public function setRequiresCathlab(bool $requiresCathlab): static
    {
        $this->requiresCathlab = $requiresCathlab;

        return $this;
    }

    public function isCPR(): ?bool
    {
        return $this->isCPR;
    }

    public function setIsCPR(bool $isCPR): static
    {
        $this->isCPR = $isCPR;

        return $this;
    }

    public function isVentilated(): ?bool
    {
        return $this->isVentilated;
    }

    public function setIsVentilated(bool $isVentilated): static
    {
        $this->isVentilated = $isVentilated;

        return $this;
    }

    public function isShock(): ?bool
    {
        return $this->isShock;
    }

    public function setIsShock(bool $isShock): static
    {
        $this->isShock = $isShock;

        return $this;
    }

    public function isPregnant(): ?bool
    {
        return $this->isPregnant;
    }

    public function setIsPregnant(bool $isPregnant): static
    {
        $this->isPregnant = $isPregnant;

        return $this;
    }

    public function isWorkAccident(): ?bool
    {
        return $this->isWorkAccident;
    }

    public function setIsWorkAccident(bool $isWorkAccident): static
    {
        $this->isWorkAccident = $isWorkAccident;

        return $this;
    }

    public function isWithPhysician(): ?bool
    {
        return $this->isWithPhysician;
    }

    public function setIsWithPhysician(bool $isWithPhysician): static
    {
        $this->isWithPhysician = $isWithPhysician;

        return $this;
    }

    public function getTransportType(): ?AllocationTransportType
    {
        return $this->transportType;
    }

    public function setTransportType(?AllocationTransportType $transportType): static
    {
        $this->transportType = $transportType;

        return $this;
    }

    public function getUrgency(): ?AllocationUrgency
    {
        return $this->urgency;
    }

    public function setUrgency(AllocationUrgency $urgency): static
    {
        $this->urgency = $urgency;

        return $this;
    }

    public function getSpeciality(): ?Speciality
    {
        return $this->speciality;
    }

    public function setSpeciality(?Speciality $speciality): static
    {
        $this->speciality = $speciality;

        return $this;
    }

    public function getDepartment(): ?Department
    {
        return $this->department;
    }

    public function setDepartment(?Department $department): static
    {
        $this->department = $department;

        return $this;
    }

    public function isDepartmentWasClosed(): ?bool
    {
        return $this->departmentWasClosed;
    }

    public function setDepartmentWasClosed(bool $departmentWasClosed): static
    {
        $this->departmentWasClosed = $departmentWasClosed;

        return $this;
    }

    public function getOccasion(): ?Occasion
    {
        return $this->occasion;
    }

    public function setOccasion(?Occasion $occasion): static
    {
        $this->occasion = $occasion;

        return $this;
    }

    public function getAssignment(): ?Assignment
    {
        return $this->assignment;
    }

    public function setAssignment(?Assignment $assignment): static
    {
        $this->assignment = $assignment;

        return $this;
    }

    public function getInfection(): ?Infection
    {
        return $this->infection;
    }

    public function setInfection(?Infection $infection): static
    {
        $this->infection = $infection;

        return $this;
    }

    public function getSecondaryTransport(): ?SecondaryTransport
    {
        return $this->secondaryTransport;
    }

    public function setSecondaryTransport(?SecondaryTransport $secondaryTransport): static
    {
        $this->secondaryTransport = $secondaryTransport;

        return $this;
    }

    public function getIndicationRaw(): ?IndicationRaw
    {
        return $this->indicationRaw;
    }

    public function setIndicationRaw(?IndicationRaw $indicationRaw): static
    {
        $this->indicationRaw = $indicationRaw;

        return $this;
    }

    public function getIndicationNormalized(): ?IndicationNormalized
    {
        return $this->indicationNormalized;
    }

    public function setIndicationNormalized(?IndicationNormalized $indicationNormalized): static
    {
        $this->indicationNormalized = $indicationNormalized;

        return $this;
    }

    public function getSecondaryIndicationRaw(): ?IndicationRaw
    {
        return $this->secondaryIndicationRaw;
    }

    public function setSecondaryIndicationRaw(?IndicationRaw $secondaryIndicationRaw): static
    {
        $this->secondaryIndicationRaw = $secondaryIndicationRaw;

        return $this;
    }

    public function getSecondaryIndicationNormalized(): ?IndicationNormalized
    {
        return $this->secondaryIndicationNormalized;
    }

    public function setSecondaryIndicationNormalized(?IndicationNormalized $secondaryIndicationNormalized): static
    {
        $this->secondaryIndicationNormalized = $secondaryIndicationNormalized;

        return $this;
    }

    public function getAssessment(): ?Assessment
    {
        return $this->assessment;
    }

    public function setAssessment(?Assessment $assessment): void
    {
        $this->assessment = $assessment;
    }

    public function getCaseIdHash(): ?string
    {
        return $this->caseIdHash;
    }

    public function setCaseIdHash(?string $caseIdHash): static
    {
        $this->caseIdHash = $caseIdHash;

        return $this;
    }

    public function getNotes(): ?string
    {
        return $this->notes;
    }

    public function setNotes(?string $notes): static
    {
        $this->notes = $notes;

        return $this;
    }

    public function getFreeTextExtractorVersion(): ?int
    {
        return $this->freeTextExtractorVersion;
    }

    public function setFreeTextExtractorVersion(?int $freeTextExtractorVersion): static
    {
        $this->freeTextExtractorVersion = $freeTextExtractorVersion;

        return $this;
    }

    /**
     * @return list<string>|null
     */
    public function getFreeTextPathogens(): ?array
    {
        return $this->freeTextPathogens;
    }

    public function isFreeTextUnknownPathogen(): ?bool
    {
        return $this->freeTextUnknownPathogen;
    }

    /**
     * @param list<string> $pathogens pathogen codes, see `Pathogen`
     */
    public function setFreeTextPathogens(array $pathogens, bool $unknownPathogen): static
    {
        $this->freeTextPathogens = $pathogens;
        $this->freeTextUnknownPathogen = $unknownPathogen;

        return $this;
    }

    /**
     * @return Collection<int, AllocationVehicle>
     */
    public function getVehicles(): Collection
    {
        return $this->vehicles;
    }

    public function addVehicle(AllocationVehicle $vehicle): static
    {
        if (!$this->vehicles->contains($vehicle)) {
            $this->vehicles->add($vehicle);
        }

        return $this;
    }

    /**
     * @return Collection<int, AllocationReferringTerm>
     */
    public function getReferringTerms(): Collection
    {
        return $this->referringTerms;
    }

    public function addReferringTerm(AllocationReferringTerm $referringTerm): static
    {
        if (!$this->referringTerms->contains($referringTerm)) {
            $this->referringTerms->add($referringTerm);
        }

        return $this;
    }
}
