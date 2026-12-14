<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Application\Export;

use App\Shared\Application\Export\ExportAuditLogger;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

/**
 * The logger persists and flushes the audit entry itself, so it writes to the test database.
 */
final class ExportAuditLoggerTest extends DatabaseKernelTestCase
{
    private const string SESSION_REF = '0193a4b2-6f1e-4c55-9d3e-2a1b0c9d8e7f';

    public function testTheEntryKeepsTheExportDetailsTheUpstreamRequestIdAndTheSessionButNoClientData(): void
    {
        self::bootKernel();
        $context = new AuditContext();
        $context->setRequestId('rid');
        $context->setOrigin(AuditContext::ORIGIN_HTTP);
        $context->setUpstreamRequestId('proxy-42');
        $context->setSessionRef(self::SESSION_REF);
        $context->setClientIp('1.2.3.4');
        $context->setUserAgent('ua');

        $this->logger($context)->log(UserFactory::createOne(), 'own_hospital_allocations', [1], ['year' => 2026], 3, false, true);

        $entry = $this->storedEntry();
        self::assertSame(
            [
                'exporterKey' => 'own_hospital_allocations',
                'hospitalIds' => [1],
                'filters' => ['year' => 2026],
                'rowCount' => 3,
                'blocked' => false,
                'success' => true,
                'upstreamRequestId' => 'proxy-42',
            ],
            $entry->getMetadata(),
        );
        self::assertSame(self::SESSION_REF, $entry->getSessionRef());
        self::assertSame('2026-11-13 10:00:00', $entry->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertSame(AuditEntry::OUTCOME_SUCCESS, $entry->getOutcome());
    }

    public function testWithoutUpstreamRequestIdAndSessionTheEntryHasNeither(): void
    {
        self::bootKernel();
        $context = new AuditContext();
        $context->setRequestId('rid');

        $this->logger($context)->log(UserFactory::createOne(), 'own_hospital_allocations', [1], [], 3, false, true);

        $entry = $this->storedEntry();
        self::assertArrayNotHasKey('upstreamRequestId', $entry->getMetadata() ?? []);
        self::assertNull($entry->getSessionRef());
    }

    private function logger(AuditContext $context): ExportAuditLogger
    {
        return new ExportAuditLogger($this->entityManager(), $context, new MockClock('2026-11-13 10:00:00'));
    }

    private function storedEntry(): AuditEntry
    {
        $this->entityManager()->clear();
        $entries = $this->entityManager()->getRepository(AuditEntry::class)->findBy(['action' => 'export']);
        self::assertCount(1, $entries);

        return $entries[0];
    }

    private function entityManager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }
}
