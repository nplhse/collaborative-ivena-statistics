<?php

declare(strict_types=1);

namespace App\User\Application\LoginFailure;

use App\Shared\Application\DateTime\CalendarBucket;
use App\User\Domain\Entity\LoginFailureDaily;

/**
 * Failed sign-ins of the finished days of a period for the admin dashboard (#1487, #2656), as one bar per day,
 * calendar week or calendar month. Attempts are failures plus refused attempts. A day without a daily row is not
 * counted (before counting started, or the job did not run); a bar without any counted day stays null. A bar is
 * flagged when one of its days is flagged.
 *
 * @psalm-suppress PossiblyUnusedProperty Read by Twig templates.
 */
final readonly class LoginFailureTrend
{
    /** Days of the sign-in security page. */
    public const int DAYS = 30;

    /**
     * @param list<array{date: \DateTimeImmutable, until: \DateTimeImmutable, attempts: ?int, flagged: bool}> $days bars, oldest
     *                                                                                                              first; `date` and `until` are the first and the last day
     */
    private function __construct(
        public array $days,
        public int $attempts,
        public int $flaggedDays,
        public int $lockedAccounts,
    ) {
    }

    /**
     * @param list<LoginFailureDaily> $daily
     * @param \DateTimeImmutable      $from  start of the first day
     * @param \DateTimeImmutable      $today start of today; the period ends with yesterday
     */
    public static function build(array $daily, int $lockedAccounts, \DateTimeImmutable $from, \DateTimeImmutable $today, CalendarBucket $bucket = CalendarBucket::Day): self
    {
        $byDate = [];
        foreach ($daily as $row) {
            $byDate[$row->getDate()->format('Y-m-d')] = $row;
        }

        $days = [];
        $attempts = 0;
        $flaggedDays = 0;
        foreach ($bucket->fit($from, $today)->groups($from, $today) as $group) {
            $groupAttempts = null;
            $groupFlagged = false;
            for ($date = $group['from']; $date < $group['toExclusive']; $date = $date->modify('+1 day')) {
                $row = $byDate[$date->format('Y-m-d')] ?? null;
                if (null === $row) {
                    continue;
                }

                $groupAttempts = ($groupAttempts ?? 0) + $row->getFailures() + $row->getRefused();
                $groupFlagged = $groupFlagged || $row->isFlagged();
                $flaggedDays += $row->isFlagged() ? 1 : 0;
            }

            $days[] = ['date' => $group['from'], 'until' => $group['toExclusive']->modify('-1 day'), 'attempts' => $groupAttempts, 'flagged' => $groupFlagged];
            $attempts += $groupAttempts ?? 0;
        }

        return new self($days, $attempts, $flaggedDays, $lockedAccounts);
    }

    /**
     * Largest attempts of one bar, at least 1, to scale the bars.
     *
     * @psalm-suppress PossiblyUnusedMethod Called from Twig.
     */
    public function peak(): int
    {
        return max([1, ...array_map(static fn (array $day): int => $day['attempts'] ?? 0, $this->days)]);
    }
}
