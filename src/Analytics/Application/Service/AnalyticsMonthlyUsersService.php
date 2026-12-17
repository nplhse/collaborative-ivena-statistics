<?php

declare(strict_types=1);

namespace App\Analytics\Application\Service;

use App\Analytics\Domain\AnalyticsCalendar;
use App\Analytics\Domain\Entity\AnalyticsActiveUsersMonthly;
use App\Analytics\Infrastructure\Query\AnalyticsMonthlyUsersQuery;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;

/**
 * Counts the distinct users of every ended calendar month whose raw rows are complete (#2695). The scheduled
 * aggregation runs it after the days and before retention, so the raw rows of the month are still there.
 */
final readonly class AnalyticsMonthlyUsersService
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private AnalyticsMonthlyUsersQuery $query,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return list<string> the counted months (`Y-m`)
     */
    public function countEndedMonths(): array
    {
        $currentMonth = AnalyticsCalendar::startOfToday()->modify('first day of this month');
        $counted = [];
        foreach ($this->query->countableEndedMonths($currentMonth) as $month) {
            $users = $this->query->distinctUsersBetween($month, $month->modify('first day of next month'));
            $this->entityManager->persist(new AnalyticsActiveUsersMonthly($month, $users, Clock::get()->now()));
            $counted[] = $month->format('Y-m');
        }
        $this->entityManager->flush();

        return $counted;
    }

    /**
     * Distinct users of the current month up to now, counted from the raw rows; they are complete, because the
     * first day of the month is never older than the retention period.
     */
    public function currentMonthToDate(): int
    {
        $currentMonth = AnalyticsCalendar::startOfToday()->modify('first day of this month');

        return $this->query->distinctUsersBetween($currentMonth, AnalyticsCalendar::startOfToday()->modify('+1 day'));
    }
}
