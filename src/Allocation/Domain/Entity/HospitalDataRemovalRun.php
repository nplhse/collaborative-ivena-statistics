<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use App\User\Domain\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One removal of a hospital's data (#1539, ADR 052 section 9), with the state of each step, so that the person who
 * started it can follow it like an import. The steps are the participants' keys in the order they run; each holds its
 * status and, once done, the rows it removed. No removed value is stored.
 *
 * The background job writes the progress with SQL (HospitalDataRemovalProgress); the pages read this entity.
 */
#[ORM\Entity]
#[ORM\Table(name: 'hospital_data_removal_run')]
#[ORM\Index(name: 'idx_hospital_data_removal_run_hospital', columns: ['hospital_id', 'requested_at'])]
class HospitalDataRemovalRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Hospital::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Hospital $hospital;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $requestedBy;

    #[ORM\Column(length: 16, enumType: HospitalDataRemovalStatus::class)]
    private HospitalDataRemovalStatus $status = HospitalDataRemovalStatus::Pending;

    /** @var array<string, array{status: string, counts?: array<string, int>}> step key => state, in run order */
    #[ORM\Column(type: Types::JSON)]
    private array $steps;

    #[ORM\Column]
    private \DateTimeImmutable $requestedAt;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    /**
     * @param list<string> $stepKeys
     */
    public function __construct(Hospital $hospital, ?User $requestedBy, array $stepKeys, \DateTimeImmutable $requestedAt)
    {
        $this->hospital = $hospital;
        $this->requestedBy = $requestedBy;
        $this->requestedAt = $requestedAt;
        $this->steps = [];
        foreach ($stepKeys as $key) {
            $this->steps[$key] = ['status' => HospitalDataRemovalStatus::Pending->value];
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospital(): Hospital
    {
        return $this->hospital;
    }

    public function getRequestedBy(): ?User
    {
        return $this->requestedBy;
    }

    public function getStatus(): HospitalDataRemovalStatus
    {
        return $this->status;
    }

    /**
     * @return array<string, array{status: string, counts?: array<string, int>}>
     */
    public function getSteps(): array
    {
        return $this->steps;
    }

    public function getRequestedAt(): \DateTimeImmutable
    {
        return $this->requestedAt;
    }

    public function getFinishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }
}
