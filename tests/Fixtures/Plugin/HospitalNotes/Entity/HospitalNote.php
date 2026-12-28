<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\HospitalNotes\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A note of the test-only plugin `hospital_notes_test` (#2894). References its hospital and author by id only; the
 * constraints are in the bundle's migration. The tests write notes with SQL.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'test_hospital_note')]
#[ORM\Index(name: 'idx_test_hospital_note_hospital', columns: ['hospital_id'])]
#[ORM\Index(name: 'idx_test_hospital_note_author', columns: ['author_id'])]
class HospitalNote
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column]
        private int $hospitalId,
        #[ORM\Column(type: Types::TEXT)]
        private string $note,
        #[ORM\Column(nullable: true)]
        private ?int $authorId = null,
        #[ORM\Column(length: 100, nullable: true)]
        private ?string $signedAs = null,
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

    public function getNote(): string
    {
        return $this->note;
    }

    public function getAuthorId(): ?int
    {
        return $this->authorId;
    }

    public function getSignedAs(): ?string
    {
        return $this->signedAs;
    }
}
