<?php

declare(strict_types=1);

namespace App\Allocation\Domain\Entity;

use App\Allocation\Domain\ReferenceNameKey;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Another spelling of a catalog entry in IVENA exports. The import resolves it to the entry it belongs to.
 */
#[ORM\MappedSuperclass]
abstract class ReferenceNameAlias implements \Stringable
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column(length: 255)]
    private string $normalizedName;

    #[ORM\Column(length: 64)]
    private string $classification;

    #[ORM\Column(length: 64)]
    private string $source;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validFrom = null;

    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note;

    public function __construct(
        string $name,
        string $classification,
        string $source,
        ?string $note = null,
        ?string $validFrom = null,
        ?string $validTo = null,
    ) {
        $this->name = $name;
        $this->normalizedName = ReferenceNameKey::normalize($name);
        $this->classification = $classification;
        $this->source = $source;
        $this->note = $note;
        $this->validFrom = $this->parseDate($validFrom);
        $this->validTo = $this->parseDate($validTo);
    }

    /** The catalog entry the alias belongs to; null only in an unsaved form. */
    abstract public function getOwner(): Department|Speciality|Assignment|Occasion|Infection|null;

    /**
     * One line per alias, sorted by name.
     *
     * @param Collection<int, covariant self> $aliases
     */
    public static function describe(Collection $aliases): string
    {
        $aliases = $aliases->toArray();
        usort($aliases, static fn (self $left, self $right): int => $left->name <=> $right->name);

        return implode("\n", array_map(
            static fn (self $alias): string => sprintf('%s (%s, %s)', $alias->name, $alias->classification, $alias->source),
            $aliases,
        ));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = trim($name);
        $this->normalizedName = ReferenceNameKey::normalize($name);
    }

    public function getNormalizedName(): string
    {
        return $this->normalizedName;
    }

    public function getClassification(): string
    {
        return $this->classification;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getValidFrom(): ?\DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }

    public function matches(string $classification, string $source, ?string $note, ?string $validFrom, ?string $validTo): bool
    {
        return $this->classification === $classification
            && $this->source === $source
            && $this->note === $note
            && $this->formatDate($this->validFrom) === $validFrom
            && $this->formatDate($this->validTo) === $validTo;
    }

    public function applyMetadata(string $classification, string $source, ?string $note, ?string $validFrom, ?string $validTo): void
    {
        $this->classification = $classification;
        $this->source = $source;
        $this->note = $note;
        $this->validFrom = $this->parseDate($validFrom);
        $this->validTo = $this->parseDate($validTo);
    }

    private function parseDate(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$date instanceof \DateTimeImmutable) {
            throw new \InvalidArgumentException(sprintf('Alias date "%s" must use Y-m-d.', $value));
        }

        return $date;
    }

    private function formatDate(?\DateTimeImmutable $date): ?string
    {
        return $date?->format('Y-m-d');
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->name;
    }
}
