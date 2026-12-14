<?php

declare(strict_types=1);

namespace App\Import\Application\Quality;

use App\Import\Application\Analysis\DTO\ClassifiedRejectReason;

/**
 * A field + reason, optionally with one value, as the import quality page links and acts on it (#2113).
 *
 * The value is the one RejectReasonClassifier returns: the rejected value of a catalog or code field, or the
 * placeholder "present" / "empty" for masked fields.
 */
final readonly class RejectReasonFilter
{
    public function __construct(
        public string $field,
        public string $reason,
        public ?string $value = null,
    ) {
    }

    public static function fromParameters(?string $field, ?string $reason, ?string $value): ?self
    {
        if (null === $field || '' === $field || null === $reason || '' === $reason) {
            return null;
        }

        return new self($field, $reason, null === $value || '' === $value ? null : $value);
    }

    public function matches(ClassifiedRejectReason $classified): bool
    {
        return $classified->field === $this->field
            && $classified->reason === $this->reason
            && (null === $this->value || $classified->value === $this->value);
    }
}
