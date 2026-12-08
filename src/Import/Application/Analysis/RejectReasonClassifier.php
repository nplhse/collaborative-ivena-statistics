<?php

declare(strict_types=1);

namespace App\Import\Application\Analysis;

use App\Import\Application\Analysis\DTO\ClassifiedRejectReason;

/**
 * Turns one reject message into a stable reason key for the import quality page (#2113).
 *
 * The field and the rejected value come from RejectMessageNormalizer. The reason is the message without
 * the field name and without the value, so the same error with different values (for example an unknown
 * department "Geriatrie" or "Palliativ") gives the same reason.
 *
 * Values are kept only for catalog and code fields. For every other field (free text, case number, dates
 * and times, age, unknown fields) the value is replaced by "value present" or "(empty)" before it leaves
 * this class, so it can never reach a page or a URL.
 */
final readonly class RejectReasonClassifier
{
    public const string VALUE_PRESENT = 'present';

    public const string VALUE_EMPTY = 'empty';

    private const string NORMALIZER_EMPTY = '(empty)';

    /**
     * Fields whose rejected values are catalog entries or codes and may be shown. Everything else is masked.
     *
     * @var list<string>
     */
    private const array VALUE_FIELDS = [
        'hospital',
        'dispatchArea',
        // The state of a dispatch area is looked up by the dispatch area name, so the value is that name.
        'state for dispatchArea',
        'speciality',
        'department',
        'departmentWasClosed',
        'assignment',
        'occasion',
        'secondaryTransport',
        'infection',
        'urgency',
        'indicationCode',
        'indication',
        'secondaryIndicationCode',
        'secondaryIndication',
        'gender',
        'transportType',
        'requiresResus',
        'requiresCathlab',
        'isCPR',
        'isVentilated',
        'isShock',
        'isPregnant',
        'isWorkAccident',
        'isWithPhysician',
    ];

    public function __construct(
        private RejectMessageNormalizer $normalizer = new RejectMessageNormalizer(),
    ) {
    }

    public static function showsValue(string $field): bool
    {
        return \in_array($field, self::VALUE_FIELDS, true);
    }

    /**
     * @param array<string, mixed> $row
     */
    public function classify(string $message, array $row): ?ClassifiedRejectReason
    {
        $message = trim($message);
        if ('' === $message) {
            return null;
        }

        $normalized = $this->normalizer->normalize($message, $row);
        $field = $normalized['field'];
        $rawValue = $normalized['rejected_value'];
        // ImportException::summarize() puts the value last; the normalizer stops at its first quote.
        if (1 === preg_match('/\|\s*value="(.*)"\s*$/s', $message, $matches)) {
            $rawValue = trim($matches[1]);
        }

        $isEmpty = '' === $rawValue || self::NORMALIZER_EMPTY === $rawValue;

        if (self::showsValue($field)) {
            $value = $isEmpty ? self::VALUE_EMPTY : $rawValue;
            $masked = $isEmpty;
        } else {
            $value = $isEmpty ? self::VALUE_EMPTY : self::VALUE_PRESENT;
            $masked = true;
        }

        return new ClassifiedRejectReason($field, $this->reasonText($message, $field), $value, $masked);
    }

    /**
     * The message without the value and the field: `CODE | Text | field=x | value="y"` → `CODE | Text`,
     * `field: Text` → `Text`.
     */
    private function reasonText(string $message, string $field): string
    {
        // ImportException::summarize() puts the value last; it may contain quotes or pipes itself.
        $reason = (string) preg_replace('/\s*\|\s*value=".*$/s', '', $message);
        $reason = (string) preg_replace('/\s*\|\s*field=[^|]*/', '', $reason);

        $prefix = $field.': ';
        if (str_starts_with($reason, $prefix)) {
            $reason = substr($reason, \strlen($prefix));
        } elseif (str_starts_with($reason, '['.$field.']: ')) {
            $reason = substr($reason, \strlen($field) + 4);
        }

        $reason = trim($reason);

        return '' === $reason ? $message : $reason;
    }
}
