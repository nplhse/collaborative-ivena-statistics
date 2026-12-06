<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Integration\Allocation;

use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class HospitalParticipationFixtureTest extends KernelTestCase
{
    use LoadsFixtureGroups;

    #[Test]
    public function participationGroupAssignsOwnersAndAssociateGrant(): void
    {
        self::bootKernel();

        $this->loadFixtureGroups(['participation'], true);

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        $participating = (int) $connection->fetchOne('SELECT COUNT(*) FROM hospital WHERE is_participating = true');
        $total = (int) $connection->fetchOne('SELECT COUNT(*) FROM hospital');
        self::assertGreaterThan(0, $participating);
        self::assertLessThan($total, $participating, 'only a part of the hospitals takes part');
        self::assertSame($participating, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM hospital WHERE is_participating = true AND owner_id IS NOT NULL AND participating_since IS NOT NULL',
        ));
        self::assertSame($total - $participating, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM hospital WHERE is_participating = false AND owner_id IS NULL',
        ));
        self::assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM hospital h
             INNER JOIN "user" u ON u.id = h.owner_id
             WHERE h.is_participating = true AND u.username = :username',
            ['username' => 'foo'],
        ), 'the demo user owns exactly one participating hospital, drawn from the active ones');
        self::assertSame(1, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM hospital_access_grant g
             INNER JOIN "user" owner ON owner.id = g.created_by_id
             INNER JOIN "user" grantee ON grantee.id = g.user_id
             WHERE owner.username = :owner AND grantee.username = :grantee AND g.permissions = :permissions',
            [
                'owner' => 'foo',
                'grantee' => 'associate',
                'permissions' => 15,
            ],
        ));
    }
}
