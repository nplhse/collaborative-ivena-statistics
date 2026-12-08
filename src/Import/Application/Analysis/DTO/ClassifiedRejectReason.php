<?php

declare(strict_types=1);

namespace App\Import\Application\Analysis\DTO;

/**
 * One reject message as field + reason + value (#2113).
 *
 * `value` is the rejected value for catalog and code fields; with `masked` it is one of the placeholders
 * RejectReasonClassifier::VALUE_PRESENT or VALUE_EMPTY instead.
 */
final readonly class ClassifiedRejectReason
{
    public function __construct(
        public string $field,
        public string $reason,
        public string $value,
        public bool $masked,
    ) {
    }

    public function reasonKey(): string
    {
        return $this->field."\u{1F}".$this->reason;
    }

    public function valueKey(): string
    {
        return $this->reasonKey()."\u{1F}".($this->masked ? '#' : '=').$this->value;
    }
}
