<?php

declare(strict_types=1);

namespace App\Import\Application\DTO\Quality;

use App\Import\Application\Analysis\DTO\ClassifiedRejectReason;
use App\Import\Application\Quality\RejectReasonFilter;

/**
 * Classified reject reasons of one import as counts of rejected rows (#2113, #1574): per field + reason and per
 * field + reason + value, each row counted once. The import quality page needs nothing more, so these counts are
 * stored on the import when its rejected rows are deleted after the raw data retention, and the page stays the same.
 *
 * Values follow RejectReasonClassifier: catalog and code values as they are, any other value masked.
 *
 * @psalm-type ReasonCount = array{field: string, reason: string, rows: int}
 * @psalm-type ValueCount = array{field: string, reason: string, value: string, masked: bool, rows: int}
 */
final class ImportRejectReasonCounts
{
    /** @var array<string, ReasonCount> */
    private array $reasons = [];

    /** @var array<string, ValueCount> */
    private array $values = [];

    /**
     * Counts one rejected row with its classified messages.
     *
     * @param list<ClassifiedRejectReason> $classified
     */
    public function addRow(array $classified): void
    {
        $seenReasons = [];
        $seenValues = [];
        foreach ($classified as $reason) {
            $reasonKey = $reason->reasonKey();
            if (!isset($seenReasons[$reasonKey])) {
                $seenReasons[$reasonKey] = true;
                $this->reasons[$reasonKey] ??= ['field' => $reason->field, 'reason' => $reason->reason, 'rows' => 0];
                ++$this->reasons[$reasonKey]['rows'];
            }

            $valueKey = $reason->valueKey();
            if (!isset($seenValues[$valueKey])) {
                $seenValues[$valueKey] = true;
                $this->values[$valueKey] ??= ['field' => $reason->field, 'reason' => $reason->reason, 'value' => $reason->value, 'masked' => $reason->masked, 'rows' => 0];
                ++$this->values[$valueKey]['rows'];
            }
        }
    }

    /**
     * @return array<string, ReasonCount> by ClassifiedRejectReason::reasonKey()
     */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /**
     * @return array<string, ValueCount> by ClassifiedRejectReason::valueKey()
     */
    public function values(): array
    {
        return $this->values;
    }

    public function matches(RejectReasonFilter $filter): bool
    {
        return array_any(
            $this->values,
            static fn (array $value): bool => $filter->matches(new ClassifiedRejectReason($value['field'], $value['reason'], $value['value'], $value['masked'])),
        );
    }

    /**
     * @return array{reasons: list<ReasonCount>, values: list<ValueCount>}
     */
    public function toArray(): array
    {
        return ['reasons' => array_values($this->reasons), 'values' => array_values($this->values)];
    }

    /**
     * @param array<array-key, mixed> $stored as written by toArray()
     */
    public static function fromArray(array $stored): self
    {
        $counts = new self();
        foreach (\is_array($stored['reasons'] ?? null) ? $stored['reasons'] : [] as $item) {
            if (\is_array($item)) {
                $reason = new ClassifiedRejectReason((string) ($item['field'] ?? ''), (string) ($item['reason'] ?? ''), '', false);
                $counts->reasons[$reason->reasonKey()] = ['field' => $reason->field, 'reason' => $reason->reason, 'rows' => (int) ($item['rows'] ?? 0)];
            }
        }
        foreach (\is_array($stored['values'] ?? null) ? $stored['values'] : [] as $item) {
            if (\is_array($item)) {
                $value = new ClassifiedRejectReason((string) ($item['field'] ?? ''), (string) ($item['reason'] ?? ''), (string) ($item['value'] ?? ''), (bool) ($item['masked'] ?? false));
                $counts->values[$value->valueKey()] = ['field' => $value->field, 'reason' => $value->reason, 'value' => $value->value, 'masked' => $value->masked, 'rows' => (int) ($item['rows'] ?? 0)];
            }
        }

        return $counts;
    }
}
