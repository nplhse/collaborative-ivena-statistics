<?php

declare(strict_types=1);

namespace App\Shared\Application\DateTime;

/**
 * Calendar unit that groups the days of a chart (#2656): one point per day, per calendar week (Monday to Sunday), per
 * calendar month or per calendar year. The first and the last group of a period can be partial.
 */
enum CalendarBucket: string
{
    case Day = 'day';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /** More calendar months than this are shown as calendar years. */
    public const int MAX_MONTHS = 36;

    /**
     * Start of the group that contains `$day` (start of a day), in the time zone of `$day`.
     */
    public function start(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return match ($this) {
            self::Day => $day,
            self::Week => $day->modify(\sprintf('-%d days', (int) $day->format('N') - 1)),
            self::Month => $day->modify('first day of this month'),
            self::Year => $day->setDate((int) $day->format('Y'), 1, 1),
        };
    }

    /**
     * Start of the next group.
     */
    public function next(\DateTimeImmutable $start): \DateTimeImmutable
    {
        return match ($this) {
            self::Day => $start->modify('+1 day'),
            self::Week => $start->modify('+7 days'),
            self::Month => $start->modify('first day of next month'),
            self::Year => $start->modify('+1 year'),
        };
    }

    /**
     * The unit for a period: months become years when the period spans more than MAX_MONTHS calendar months, so a
     * chart of all data keeps a readable number of points as the data grows.
     */
    public function fit(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): self
    {
        return self::Month === $this && \count($this->groups($from, $toExclusive)) > self::MAX_MONTHS ? self::Year : $this;
    }

    /**
     * Groups from the one containing `$from` to the one containing the day before `$toExclusive`, each with the part
     * that lies inside the period. An empty period has no group.
     *
     * @return list<array{start: \DateTimeImmutable, from: \DateTimeImmutable, toExclusive: \DateTimeImmutable}>
     */
    public function groups(\DateTimeImmutable $from, \DateTimeImmutable $toExclusive): array
    {
        $groups = [];
        if ($from >= $toExclusive) {
            return $groups;
        }

        for ($start = $this->start($from); $start < $toExclusive; $start = $this->next($start)) {
            $next = $this->next($start);
            $groups[] = ['start' => $start, 'from' => max($start, $from), 'toExclusive' => min($next, $toExclusive)];
        }

        return $groups;
    }

    /**
     * Axis label of a group: the day, the Monday of the week, the month or the year.
     */
    public function label(\DateTimeImmutable $start): string
    {
        return $start->format(match ($this) {
            self::Day, self::Week => 'd.m.',
            self::Month => 'm/Y',
            self::Year => 'Y',
        });
    }
}
