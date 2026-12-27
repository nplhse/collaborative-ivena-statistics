<?php

declare(strict_types=1);

namespace App\Allocation\Application\ReferenceCatalog\Package;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Department, speciality, assignment, occasion or infection with its aliases.
 */
final readonly class AliasedEntry implements CatalogEntry
{
    /**
     * @param list<AliasEntry> $aliases
     */
    public function __construct(
        #[Assert\Uuid]
        #[\Override]
        public string $id,
        #[Assert\NotBlank]
        #[Assert\Length(max: 255)]
        #[\Override]
        public string $name,
        #[Assert\Valid]
        public array $aliases = [],
    ) {
    }
}
