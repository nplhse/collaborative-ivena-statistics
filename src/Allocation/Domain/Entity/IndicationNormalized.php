<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Infrastructure\Repository\IndicationNormalizedRepository;
use App\Shared\Domain\Traits\Blamable;
use App\Shared\Domain\Traits\HasRequiredPublicId;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: IndicationNormalizedRepository::class)]
#[ORM\HasLifecycleCallbacks()]
#[ORM\Index(name: 'idx_indication_normalized_code', columns: ['code'])]
class IndicationNormalized implements \Stringable
{
    use Blamable;
    use HasRequiredPublicId;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private ?int $code = null;

    #[ORM\Column(length: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column()]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false)]
    protected ?User $createdBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    protected ?User $updatedBy = null;

    /**
     * @var Collection<int, IndicationRaw>
     */
    #[ORM\OneToMany(targetEntity: IndicationRaw::class, mappedBy: 'target')]
    private Collection $children;

    /**
     * @var Collection<int, IndicationGroup>
     */
    #[ORM\ManyToMany(targetEntity: IndicationGroup::class, mappedBy: 'indications')]
    private Collection $groups;

    public function __construct()
    {
        $this->createdAt = Clock::get()->now();
        $this->children = new ArrayCollection();
        $this->groups = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCode(): ?int
    {
        return $this->code;
    }

    public function setCode(int $code): static
    {
        $this->code = $code;

        return $this;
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

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): static
    {
        $this->note = $note;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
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
     * @return Collection<int, IndicationRaw>
     */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function addChild(IndicationRaw $child): static
    {
        if (!$this->children->contains($child)) {
            $this->children->add($child);
            $child->setTarget($this);
        }

        return $this;
    }

    public function removeChild(IndicationRaw $child): static
    {
        // set the owning side to null (unless already changed)
        if ($this->children->removeElement($child) && $child->getTarget() === $this) {
            $child->setTarget(null);
        }

        return $this;
    }

    /** @return Collection<int, IndicationGroup> */
    public function getGroups(): Collection
    {
        return $this->groups;
    }

    public function addGroup(IndicationGroup $group): static
    {
        if (!$this->groups->contains($group)) {
            $this->groups->add($group);
            $group->addIndication($this);
        }

        return $this;
    }

    public function removeGroup(IndicationGroup $group): static
    {
        if ($this->groups->removeElement($group)) {
            $group->removeIndication($this);
        }

        return $this;
    }
}
