<?php

declare(strict_types=1);

namespace App\Shared\UI\Console\Input;

/**
 * Calendar days selected with the common console options `--from`, `--to` (YYYY-MM-DD, both inclusive) and `--days`
 * (#953). Without `--from`, the range is the last `--days` days ending yesterday; `--from` without `--to` runs through
 * yesterday. `--days` cannot be combined with `--from`, and `--to` needs `--from`.
 */
final readonly class DayRange
{
    public const int MAX_DAYS = 366;

    /**
     * @param non-empty-list<\DateTimeImmutable> $days midnight of each day, oldest first
     */
    private function __construct(
        public array $days,
    ) {
    }

    /**
     * @param \DateTimeImmutable $yesterday any time on the last day the default range covers, in the range's time zone
     *
     * @throws \InvalidArgumentException with a message for the console when the options are invalid
     */
    public static function fromOptions(?string $from, ?string $to, ?int $days, int $defaultDays, \DateTimeImmutable $yesterday): self
    {
        $timezone = $yesterday->getTimezone();
        $lastDefaultDay = $yesterday->setTime(0, 0);
        $from = '' === $from ? null : $from;
        $to = '' === $to ? null : $to;

        if (null === $from) {
            if (null !== $to) {
                throw new \InvalidArgumentException('The --to option needs --from.');
            }

            $first = $lastDefaultDay->sub(new \DateInterval(sprintf('P%dD', self::checkedDays($days ?? $defaultDays) - 1)));

            return self::between($first, $lastDefaultDay);
        }

        if (null !== $days) {
            throw new \InvalidArgumentException('The --days option cannot be combined with --from.');
        }

        $start = self::parse($from, '--from', $timezone);
        $end = null === $to ? $lastDefaultDay : self::parse($to, '--to', $timezone);
        if ($start > $end) {
            throw new \InvalidArgumentException(sprintf('--from (%s) must not be after %s.', $start->format('Y-m-d'), $end->format('Y-m-d')));
        }

        return self::between($start, $end);
    }

    public function count(): int
    {
        return \count($this->days);
    }

    public function first(): \DateTimeImmutable
    {
        return $this->days[0];
    }

    public function last(): \DateTimeImmutable
    {
        return $this->days[\count($this->days) - 1];
    }

    /** `2026-05-01` for one day, `2026-05-01 … 2026-05-31` for several. */
    public function label(): string
    {
        $first = $this->first()->format('Y-m-d');
        $last = $this->last()->format('Y-m-d');

        return $first === $last ? $first : sprintf('%s … %s', $first, $last);
    }

    private static function between(\DateTimeImmutable $start, \DateTimeImmutable $end): self
    {
        $count = (int) $start->diff($end)->days + 1;
        if ($count > self::MAX_DAYS) {
            throw new \InvalidArgumentException(sprintf('The range covers %d days; at most %d days are allowed.', $count, self::MAX_DAYS));
        }

        $days = [$start];
        for ($offset = 1; $offset < $count; ++$offset) {
            $days[] = $start->add(new \DateInterval(sprintf('P%dD', $offset)));
        }

        return new self($days);
    }

    private static function checkedDays(int $days): int
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw new \InvalidArgumentException(sprintf('The --days option must be between 1 and %d.', self::MAX_DAYS));
        }

        return $days;
    }

    private static function parse(string $value, string $option, \DateTimeZone $timezone): \DateTimeImmutable
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        $errors = \DateTimeImmutable::getLastErrors();
        if (
            false === $parsed
            || ($errors['warning_count'] ?? 0) > 0
            || ($errors['error_count'] ?? 0) > 0
            || $parsed->format('Y-m-d') !== $value
        ) {
            throw new \InvalidArgumentException(sprintf('Invalid %s "%s". Expected format YYYY-MM-DD.', $option, $value));
        }

        return $parsed;
    }
}
