<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\Query\ClosureAnalytics;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Statistics\ClosureAnalytics\Infrastructure\Query\ClosureGroupEventKeyQuery;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;

/**
 * Only group events of the hospital count: a cluster event with the same source group id and the group event of
 * another hospital are ignored.
 */
final class ClosureGroupEventKeyQueryTest extends DatabaseKernelTestCase
{
    public function testReturnsTheGroupEventPerSourceGroupOfTheHospital(): void
    {
        $hospital = $this->hospital();
        $other = $this->hospital();
        $groupA = $this->event($hospital, 'source_group', '215633');
        $groupB = $this->event($hospital, 'source_group', 'grp-b');
        $this->event($hospital, 'cluster', 'grp-c');
        $this->event($other, 'source_group', 'grp-b');

        $keys = $this->query()->eventKeysForSourceGroups($hospital, ['215633', 'grp-b', 'grp-c', 'grp-missing']);

        ksort($keys, SORT_STRING);
        self::assertSame(['215633' => (string) $groupA, 'grp-b' => (string) $groupB], $keys);
    }

    public function testNoSourceGroupsReadNothing(): void
    {
        $hospital = $this->hospital();
        $this->event($hospital, 'source_group', 'grp-a');

        self::assertSame([], $this->query()->eventKeysForSourceGroups($hospital, []));
    }

    private function query(): ClosureGroupEventKeyQuery
    {
        return self::getContainer()->get(ClosureGroupEventKeyQuery::class);
    }

    private function hospital(): int
    {
        $user = UserFactory::createOne();
        $state = StateFactory::createOne();

        return (int) HospitalFactory::createOne([
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state]),
            'owner' => $user,
            'createdBy' => $user,
        ])->getId();
    }

    private function event(int $hospitalId, string $eventType, string $sourceGroupId): int
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->insert('closure_event', [
            'hospital_id' => $hospitalId,
            'event_type' => $eventType,
            'grouping_key' => $eventType.'-'.$hospitalId.'-'.$sourceGroupId,
            'source_group_id' => $sourceGroupId,
            'grouping_rule' => 'source_group',
            'starts_at' => '2026-06-02 10:00:00',
            'ends_at' => '2026-06-02 11:00:00',
        ]);

        return (int) $connection->lastInsertId();
    }
}
