<?php

declare(strict_types=1);

namespace App\Encounter\Application\Assignment;

/**
 * An IVENA allocation on the conflict detail page (#1402): the one a record asked for, or the one a candidate
 * encounter is linked to.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the conflict detail page.
 */
final readonly class ConflictAllocation
{
    public function __construct(
        public int $id,
        public string $publicId,
        public \DateTimeImmutable $arrivalAt,
    ) {
    }
}
