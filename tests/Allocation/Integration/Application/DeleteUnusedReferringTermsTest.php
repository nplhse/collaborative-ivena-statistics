<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application;

use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeleteUnusedReferringTermsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use FreeTextAllocationFixture;

    /**
     * Now is 2026-05-12 10:00. Six terms, only 'genutzt' is linked to an allocation; 'neu' is 23 hours old, the others
     * are two days old. Expected: only the old open term without a link goes. Without the age limit 'neu' would go as
     * well, and a running backfill could not link it any more (#3486).
     */
    public function testOnlyOldOpenTermsWithoutAnAllocationAreDeleted(): void
    {
        self::bootKernel();
        self::mockTime('2026-05-12 10:00:00');
        $hospital = $this->createFreeTextBase()[0];
        $this->allocationWithNotes('aus KH Genutzt');
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            <<<'SQL'
INSERT INTO referring_term (term, decision, hospital_id, place, created_at) VALUES
    ('ungenutzt', NULL, NULL, NULL, '2026-05-10 10:00:00'),
    ('neu', NULL, NULL, NULL, '2026-05-11 11:00:00'),
    ('genutzt', NULL, NULL, NULL, '2026-05-10 10:00:00'),
    ('abgelehnt', 'rejected', NULL, NULL, '2026-05-10 10:00:00'),
    ('klinik', 'hospital', :hospital, NULL, '2026-05-10 10:00:00'),
    ('ort', 'place', NULL, 'Musterstadt', '2026-05-10 10:00:00')
SQL,
            ['hospital' => $hospital->getId()],
        );
        $connection->executeStatement(
            "INSERT INTO allocation_referring_term (allocation_id, referring_term_id) SELECT a.id, t.id FROM allocation a, referring_term t WHERE t.term = 'genutzt'",
        );

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeleteUnusedReferringTermsMessage());

        self::assertSame(['abgelehnt', 'genutzt', 'klinik', 'neu', 'ort'], $connection->fetchFirstColumn('SELECT term FROM referring_term ORDER BY term'));
    }
}
