<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\IndicationRawReviewStatus;
use App\Allocation\Infrastructure\Repository\IndicationRawRepository;
use App\Shared\Domain\Traits\Blamable;
use App\Shared\Domain\Traits\HasRequiredPublicId;
use App\Shared\Infrastructure\Audit\Attribute as Audit;
use App\User\Domain\Entity\User;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

#[Audit\Audited]
#[ORM\Entity(repositoryClass: IndicationRawRepository::class)]
#[ORM\HasLifecycleCallbacks()]
#[ORM\Index(name: 'idx_indication_raw_review_status', columns: ['review_status'])]
#[ORM\Index(name: 'idx_indication_raw_review_status_created_at', columns: ['review_status', 'created_at'])]
#[ORM\Index(name: 'idx_indication_raw_unmatched_code', columns: ['code'], options: ['where' => '(target_id IS NULL)'])]
class IndicationRaw implements \Stringable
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

    #[ORM\Column(length: 255)]
    private ?string $hash = null;

    #[ORM\ManyToOne]
    private ?IndicationNormalized $normalized = null;

    #[ORM\ManyToOne(inversedBy: 'children')]
    private ?IndicationNormalized $target = null;

    #[ORM\Column(length: 32, enumType: IndicationRawReviewStatus::class, options: ['default' => 'unreviewed'])]
    private IndicationRawReviewStatus $reviewStatus = IndicationRawReviewStatus::Unreviewed;

    #[ORM\Column(type: \Doctrine\DBAL\Types\Types::TEXT, nullable: true)]
    private ?string $reviewComment = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $reviewedBy = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?User $firstMatchedBy = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $firstMatchedAt = null;

    public function __construct()
    {
        $this->createdAt = Clock::get()->now();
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

    public function getHash(): ?string
    {
        return $this->hash;
    }

    public function setHash(string $hash): static
    {
        $this->hash = $hash;

        return $this;
    }

    public function getNormalized(): ?IndicationNormalized
    {
        return $this->normalized;
    }

    public function setNormalized(?IndicationNormalized $normalized): static
    {
        $this->normalized = $normalized;

        return $this;
    }

    public function getTarget(): ?IndicationNormalized
    {
        return $this->target;
    }

    public function setTarget(?IndicationNormalized $target): static
    {
        $this->target = $target;
        if ($target instanceof IndicationNormalized) {
            $this->normalized = $target;
        } elseif (null === $target) {
            $this->normalized = null;
        }

        return $this;
    }

    public function getReviewStatus(): IndicationRawReviewStatus
    {
        return $this->reviewStatus;
    }

    public function setReviewStatus(IndicationRawReviewStatus $reviewStatus): static
    {
        $this->reviewStatus = $reviewStatus;

        return $this;
    }

    public function getReviewComment(): ?string
    {
        return $this->reviewComment;
    }

    public function setReviewComment(?string $reviewComment): static
    {
        $this->reviewComment = $reviewComment;

        return $this;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function setReviewedAt(?\DateTimeImmutable $reviewedAt): static
    {
        $this->reviewedAt = $reviewedAt;

        return $this;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    public function setReviewedBy(?User $reviewedBy): static
    {
        $this->reviewedBy = $reviewedBy;

        return $this;
    }

    public function getFirstMatchedBy(): ?User
    {
        return $this->firstMatchedBy;
    }

    public function setFirstMatchedBy(?User $firstMatchedBy): static
    {
        $this->firstMatchedBy = $firstMatchedBy;

        return $this;
    }

    public function getFirstMatchedAt(): ?\DateTimeImmutable
    {
        return $this->firstMatchedAt;
    }

    public function setFirstMatchedAt(?\DateTimeImmutable $firstMatchedAt): static
    {
        $this->firstMatchedAt = $firstMatchedAt;

        return $this;
    }

    /**
     * Proposes another target for an approved match. The approved match stays in `normalized`, which imports and the
     * backfill read, until the correction is approved (#3456).
     */
    public function proposeCorrection(IndicationNormalized $target): static
    {
        $this->normalized ??= $this->target;
        $this->target = $target;
        $this->reviewStatus = IndicationRawReviewStatus::NeedsReview;

        return $this;
    }

    public function hasPendingCorrection(): bool
    {
        return IndicationRawReviewStatus::NeedsReview === $this->reviewStatus
            && $this->target instanceof IndicationNormalized
            && $this->normalized instanceof IndicationNormalized
            && $this->normalized !== $this->target;
    }

    public function clearMatchAssignment(): static
    {
        $this->target = null;
        $this->normalized = null;
        $this->firstMatchedBy = null;
        $this->firstMatchedAt = null;

        return $this;
    }
}
