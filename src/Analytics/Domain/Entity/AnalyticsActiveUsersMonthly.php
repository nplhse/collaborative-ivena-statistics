<?php

declare(strict_types=1);

namespace App\Analytics\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Distinct users per Berlin calendar month (#2695), counted from the raw rows once the month has ended and only when
 * every day of the month still had its raw rows. Kept indefinitely; a month that could not be counted has no row.
 * See docs/04-features/analytics/aggregation-and-retention.md.
 */
#[ORM\Entity]
#[ORM\Table(name: 'analytics_active_users_monthly')]
#[ORM\UniqueConstraint(name: 'uniq_analytics_active_users_monthly_month', columns: ['month'])]
class AnalyticsActiveUsersMonthly
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** First day of the month. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $month;

    #[ORM\Column]
    private int $users;

    #[ORM\Column]
    private \DateTimeImmutable $countedAt;

    public function __construct(\DateTimeImmutable $month, int $users, \DateTimeImmutable $countedAt)
    {
        $this->month = $month;
        $this->users = $users;
        $this->countedAt = $countedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getMonth(): \DateTimeImmutable
    {
        return $this->month;
    }

    public function getUsers(): int
    {
        return $this->users;
    }

    public function getCountedAt(): \DateTimeImmutable
    {
        return $this->countedAt;
    }
}
