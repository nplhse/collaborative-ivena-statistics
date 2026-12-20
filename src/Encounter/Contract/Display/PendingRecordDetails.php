<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * A pending record as the conflict detail page shows it (#1402). `at`, `age` and `gender` are compared row by row with
 * the candidate encounter (null when the schema does not have the value); `fields` follow below the comparison.
 */
final readonly class PendingRecordDetails
{
    /**
     * @param string|null              $gender `M`, `F` or `X`, as the encounter's gender
     * @param list<PendingRecordField> $fields
     */
    public function __construct(
        public ?\DateTimeImmutable $at = null,
        public ?int $age = null,
        public ?string $gender = null,
        public array $fields = [],
    ) {
        if (null !== $gender && !\in_array($gender, ['M', 'F', 'X'], true)) {
            throw new \InvalidArgumentException(\sprintf('Invalid gender "%s".', $gender));
        }
    }
}
