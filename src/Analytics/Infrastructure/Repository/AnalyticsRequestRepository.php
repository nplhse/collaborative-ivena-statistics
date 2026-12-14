<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Repository;

use App\Analytics\Domain\AnalyticsCalendar;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AnalyticsRequest>
 */
final class AnalyticsRequestRepository extends ServiceEntityRepository
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, AnalyticsRequest::class);
    }

    public function save(AnalyticsRequest $request, bool $flush = true): void
    {
        $em = $this->getEntityManager();
        $em->persist($request);
        if ($flush) {
            $em->flush();
        }
    }

    /**
     * @return array{dau: int, wau: int, mau: int, sessionsLast7Days: int}
     */
    public function retentionSnapshot(): array
    {
        $conn = $this->getEntityManager()->getConnection();

        $dau = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT analytics_user_key) FROM analytics_request WHERE occurred_at >= :from AND analytics_user_key IS NOT NULL',
            ['from' => $this->startOfToday()->format('Y-m-d H:i:s')],
        );
        $wau = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT analytics_user_key) FROM analytics_request WHERE occurred_at >= :from AND analytics_user_key IS NOT NULL',
            ['from' => $this->daysAgo(6)->format('Y-m-d H:i:s')],
        );
        $mau = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT analytics_user_key) FROM analytics_request WHERE occurred_at >= :from AND analytics_user_key IS NOT NULL',
            ['from' => $this->daysAgo(29)->format('Y-m-d H:i:s')],
        );
        $sessions = (int) $conn->fetchOne(
            'SELECT COUNT(DISTINCT session_key) FROM analytics_request WHERE occurred_at >= :from AND session_key IS NOT NULL',
            ['from' => $this->daysAgo(6)->format('Y-m-d H:i:s')],
        );

        return [
            'dau' => $dau,
            'wau' => $wau,
            'mau' => $mau,
            'sessionsLast7Days' => $sessions,
        ];
    }

    private function startOfToday(): \DateTimeImmutable
    {
        return AnalyticsCalendar::startOfToday();
    }

    private function daysAgo(int $days): \DateTimeImmutable
    {
        return AnalyticsCalendar::daysAgo($days);
    }
}
