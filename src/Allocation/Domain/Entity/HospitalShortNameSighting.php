<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Infrastructure\Repository\HospitalShortNameSightingRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a short name was found (#2646): in how many stored imports of a hospital and in how many of their rows.
 * The hospital is the one the imports were made for, not necessarily the one the name belongs to. Only counts are
 * stored, no import ids and no rows.
 */
#[ORM\Entity(repositoryClass: HospitalShortNameSightingRepository::class)]
#[ORM\Table(name: 'hospital_short_name_sighting')]
#[ORM\UniqueConstraint(name: 'uniq_hospital_short_name_sighting', fields: ['shortName', 'hospital'])]
#[ORM\Index(name: 'idx_hospital_short_name_sighting_hospital', columns: ['hospital_id'])]
class HospitalShortNameSighting
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private HospitalShortName $shortName;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Hospital $hospital;

    #[ORM\Column]
    private int $importCount;

    #[ORM\Column]
    private int $rowCount;

    public function __construct(HospitalShortName $shortName, Hospital $hospital, int $importCount, int $rowCount)
    {
        $this->shortName = $shortName;
        $this->hospital = $hospital;
        $this->importCount = $importCount;
        $this->rowCount = $rowCount;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getShortName(): HospitalShortName
    {
        return $this->shortName;
    }

    public function getHospital(): Hospital
    {
        return $this->hospital;
    }

    public function getImportCount(): int
    {
        return $this->importCount;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    /** Counts one more import with its rows. */
    public function addImport(int $rowCount): void
    {
        ++$this->importCount;
        $this->rowCount += $rowCount;
    }

    public function replaceCounts(int $importCount, int $rowCount): void
    {
        $this->importCount = $importCount;
        $this->rowCount = $rowCount;
    }
}
