<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\HospitalLocation;
use App\Allocation\Domain\Enum\HospitalSize;
use App\Allocation\Domain\Enum\HospitalTier;
use App\Allocation\Domain\Enum\SubmissionRhythm;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Shared\Domain\Traits\Blamable;
use App\Shared\Domain\Traits\HasRequiredPublicId;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: HospitalRepository::class)]
#[ORM\HasLifecycleCallbacks()]
class Hospital implements \Stringable
{
    use Blamable;
    use HasRequiredPublicId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\ManyToOne(inversedBy: 'hospitals')]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $owner = null;

    #[ORM\ManyToOne(inversedBy: 'hospitals')]
    #[ORM\JoinColumn(nullable: false)]
    private ?DispatchArea $dispatchArea = null;

    #[ORM\ManyToOne(inversedBy: 'hospitals')]
    #[ORM\JoinColumn(nullable: false)]
    private ?State $state = null;

    #[ORM\Embedded(class: Address::class)]
    private Address $address;

    #[ORM\Column(enumType: HospitalLocation::class)]
    private ?HospitalLocation $location = null;

    #[ORM\Column(nullable: true, enumType: HospitalTier::class)]
    private ?HospitalTier $tier = null;

    #[ORM\Column(enumType: HospitalSize::class)]
    private ?HospitalSize $size = null;

    #[ORM\Column]
    private ?int $beds = null;

    #[ORM\Column(nullable: true)]
    private ?float $latitude = null;

    #[ORM\Column(nullable: true)]
    private ?float $longitude = null;

    #[ORM\Column(options: ['default' => false])]
    private bool $isParticipating = true;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $participatingSince = null;

    /** Set while the removal of the hospital's data runs (#1539); uploads are refused meanwhile. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dataRemovalRequestedAt = null;

    /** When the hospital's data was last removed (#1539); the hospital row itself stays. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $dataRemovedAt = null;

    /** Null: not chosen, the reminder stays monthly and the upload cycle is derived from the history (ADR 051). */
    #[ORM\Column(length: 16, nullable: true, enumType: SubmissionRhythm::class)]
    private ?SubmissionRhythm $submissionRhythm = null;

    #[ORM\Column()]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    /**
     * @var Collection<int, HospitalAccessGrant>
     */
    #[ORM\OneToMany(targetEntity: HospitalAccessGrant::class, mappedBy: 'hospital', orphanRemoval: true)]
    private Collection $accessGrants;

    /** @psalm-suppress PropertyNotSetInConstructor */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false)]
    protected ?User $createdBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    protected ?User $updatedBy = null;

    public function __construct()
    {
        $this->createdAt = Clock::get()->now();
        $this->address = new Address();
        $this->accessGrants = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getOwner(): ?User
    {
        return $this->owner;
    }

    public function setOwner(?User $owner): static
    {
        $this->owner = $owner;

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

    public function getAddress(): Address
    {
        return $this->address;
    }

    public function setAddress(Address $address): static
    {
        $this->address = $address;

        return $this;
    }

    public function getLocation(): ?HospitalLocation
    {
        return $this->location;
    }

    public function setLocation(HospitalLocation $location): static
    {
        $this->location = $location;

        return $this;
    }

    public function getTier(): ?HospitalTier
    {
        return $this->tier;
    }

    public function setTier(?HospitalTier $tier): static
    {
        $this->tier = $tier;

        return $this;
    }

    public function getSize(): ?HospitalSize
    {
        return $this->size;
    }

    public function setSize(HospitalSize $size): static
    {
        $this->size = $size;

        return $this;
    }

    public function getBeds(): ?int
    {
        return $this->beds;
    }

    public function setBeds(int $beds): static
    {
        $this->beds = $beds;

        return $this;
    }

    public function getLatitude(): ?float
    {
        return $this->latitude;
    }

    public function setLatitude(?float $latitude): static
    {
        $this->latitude = $latitude;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return $this->longitude;
    }

    public function setLongitude(?float $longitude): static
    {
        $this->longitude = $longitude;

        return $this;
    }

    public function getSubmissionRhythm(): ?SubmissionRhythm
    {
        return $this->submissionRhythm;
    }

    public function setSubmissionRhythm(?SubmissionRhythm $submissionRhythm): static
    {
        $this->submissionRhythm = $submissionRhythm;

        return $this;
    }

    public function isParticipating(): bool
    {
        return $this->isParticipating;
    }

    public function setIsParticipating(bool $isParticipating): static
    {
        if ($isParticipating && !$this->participatingSince instanceof \DateTimeImmutable) {
            $this->participatingSince = Clock::get()->now();
        }

        $this->isParticipating = $isParticipating;

        return $this;
    }

    public function getParticipatingSince(): ?\DateTimeImmutable
    {
        return $this->participatingSince;
    }

    public function setParticipatingSince(?\DateTimeImmutable $participatingSince): static
    {
        $this->participatingSince = $participatingSince;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(\DateTimeImmutable $createdAt): self
    {
        $this->createdAt = $createdAt;

        return $this;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(?\DateTimeImmutable $updatedAt): self
    {
        $this->updatedAt = $updatedAt;

        return $this;
    }

    /**
     * @return Collection<int, HospitalAccessGrant>
     */
    public function getAccessGrants(): Collection
    {
        return $this->accessGrants;
    }

    public function addAccessGrant(HospitalAccessGrant $accessGrant): static
    {
        if (!$this->accessGrants->contains($accessGrant)) {
            $this->accessGrants->add($accessGrant);
            $accessGrant->setHospital($this);
        }

        return $this;
    }

    public function removeAccessGrant(HospitalAccessGrant $accessGrant): static
    {
        $this->accessGrants->removeElement($accessGrant);

        return $this;
    }

    #[ORM\PrePersist]
    public function ensureParticipatingSinceOnPersist(): void
    {
        if ($this->isParticipating && !$this->participatingSince instanceof \DateTimeImmutable) {
            $this->participatingSince = $this->createdAt;
        }
    }

    #[ORM\PreUpdate]
    public function updateTimestamps(): void
    {
        $this->setUpdatedAt(Clock::get()->now());
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->name ?? 'No name';
    }

    /**
     * Starts the removal of the hospital's data (#1539, ADR 052 section 9): the hospital no longer participates and has
     * no responsible person; uploads are refused until the removal has finished.
     */
    public function requestDataRemoval(\DateTimeImmutable $requestedAt): void
    {
        $this->dataRemovalRequestedAt = $requestedAt;
        $this->isParticipating = false;
        $this->participatingSince = null;
        $this->owner = null;
    }

    public function completeDataRemoval(\DateTimeImmutable $removedAt): void
    {
        $this->dataRemovalRequestedAt = null;
        $this->dataRemovedAt = $removedAt;
    }

    public function isDataRemovalPending(): bool
    {
        return $this->dataRemovalRequestedAt instanceof \DateTimeImmutable;
    }

    public function getDataRemovalRequestedAt(): ?\DateTimeImmutable
    {
        return $this->dataRemovalRequestedAt;
    }

    public function getDataRemovedAt(): ?\DateTimeImmutable
    {
        return $this->dataRemovedAt;
    }
}
