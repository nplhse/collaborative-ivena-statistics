<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application;

use App\Allocation\Application\Message\DeleteUnusedReferringTermsMessage;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;

#[ResetDatabase]
final class DeleteUnusedReferringTermsTest extends KernelTestCase
{
    use FreeTextAllocationFixture;

    /**
     * Five terms, only 'genutzt' is linked to an allocation. Expected: only the open term without a link goes.
     */
    public function testOnlyOpenTermsWithoutAnAllocationAreDeleted(): void
    {
        self::bootKernel();
        $hospital = $this->createFreeTextBase()[0];
        $this->allocationWithNotes('aus KH Genutzt');
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            <<<'SQL'
INSERT INTO referring_term (term, decision, hospital_id, place, created_at) VALUES
    ('ungenutzt', NULL, NULL, NULL, '2026-05-10 10:00:00'),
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

        self::assertSame(['abgelehnt', 'genutzt', 'klinik', 'ort'], $connection->fetchFirstColumn('SELECT term FROM referring_term ORDER BY term'));
    }
}
