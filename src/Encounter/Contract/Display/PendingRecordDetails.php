<?php

declare(strict_types=1);

namespace App\Encounter\Contract\Display;

/**
 * A pending record as the conflict detail page shows it (#1402). `at`, `age` and `sex` are compared row by row with
 * the candidate encounter (null when the schema does not have the value); `fields` follow below the comparison.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by the conflict detail page.
 */
final readonly class PendingRecordDetails
{
    /**
     * @param string|null              $sex    `M`, `F` or `X`, as the encounter's sex
     * @param list<PendingRecordField> $fields
     *
     * @psalm-suppress PossiblyUnusedMethod Contract for encounter schema plugins (ADR 037); plugins and tests call it.
     */
    public function __construct(
        public ?\DateTimeImmutable $at = null,
        public ?int $age = null,
        public ?string $sex = null,
        public array $fields = [],
    ) {
        if (null !== $sex && !\in_array($sex, ['M', 'F', 'X'], true)) {
            throw new \InvalidArgumentException(\sprintf('Invalid sex "%s".', $sex));
        }
    }
}
