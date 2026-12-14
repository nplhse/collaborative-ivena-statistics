<?php

declare(strict_types=1);

namespace App\Import\Application\Retention;

/**
 * How long raw data of imports is kept (#1574): a number and a unit, written as `12M`, `90D`, `6W` or `1Y` in
 * `app.import.raw_data_retention.retention_period` (an ISO 8601 duration without the leading `P`).
 */
final readonly class RawDataRetentionPeriod
{
    public const string PATTERN = '/^([1-9]\d*)([DWMY])$/';

    private function __construct(
        public int $amount,
        public string $unit,
    ) {
    }

    /**
     * @throws \InvalidArgumentException when the value is not a number followed by D, W, M or Y
     */
    public static function fromString(string $value): self
    {
        if (1 !== preg_match(self::PATTERN, strtoupper(trim($value)), $match)) {
            throw new \InvalidArgumentException(\sprintf('The retention period "%s" is not a number followed by D, W, M or Y, for example 12M.', $value));
        }

        return new self((int) $match[1], $match[2]);
    }

    /** The point in time before which raw data is due. */
    public function cutoff(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->sub(new \DateInterval('P'.$this->amount.$this->unit));
    }

    public function toString(): string
    {
        return $this->amount.$this->unit;
    }
}
