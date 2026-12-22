<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One synthetic visit of the schema `test_visit` (#2714), the record behind an encounter it created. TestVisitHandler
 * writes visits with SQL. References hospital, import (cascade), its encounter (RESTRICT, ADR 037) and the deciding
 * account (a person column of the bundle's dataTables(), #2888) by id only; constraints are in the bundle's migration. Case key,
 * age and gender live on the encounter.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'test_visit')]
#[ORM\Index(name: 'idx_test_visit_import', columns: ['import_id'])]
#[ORM\Index(name: 'idx_test_visit_decided_by', columns: ['decided_by_id'])]
#[ORM\UniqueConstraint(name: 'uniq_test_visit', columns: ['hospital_id', 'key_generation', 'visit_fingerprint'])]
#[ORM\UniqueConstraint(name: 'uniq_test_visit_encounter', columns: ['encounter_id'])]
class TestVisit
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        private int $hospitalId,
        #[ORM\Column]
        private int $keyGeneration,
        #[ORM\Column]
        private int $importId,
        #[ORM\Column]
        private int $encounterId,
        #[ORM\Column(length: 64)]
        private string $visitFingerprint,
        #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
        private \DateTimeImmutable $arrivedAt,
        #[ORM\Column(nullable: true)]
        private ?int $decidedById = null,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHospitalId(): int
    {
        return $this->hospitalId;
    }

    public function getKeyGeneration(): int
    {
        return $this->keyGeneration;
    }

    public function getImportId(): int
    {
        return $this->importId;
    }

    public function getEncounterId(): int
    {
        return $this->encounterId;
    }

    public function getVisitFingerprint(): string
    {
        return $this->visitFingerprint;
    }

    public function getArrivedAt(): \DateTimeImmutable
    {
        return $this->arrivedAt;
    }

    public function getDecidedById(): ?int
    {
        return $this->decidedById;
    }
}
