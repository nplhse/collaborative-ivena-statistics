<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Service\ImportSourceDownloadAuditLogger;
use App\Import\Domain\Entity\Import;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\Shared\Infrastructure\Audit\Entity\AuditEntry;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\MockClock;

final class ImportSourceDownloadAuditLoggerTest extends DatabaseKernelTestCase
{
    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testLogPersistsAuditEntryWithIntentMetadata(): void
    {
        $actor = UserFactory::createOne();
        $state = StateFactory::createOne();
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]),
            'createdBy' => $actor,
        ]);
        $auditContext = new AuditContext();
        $auditContext->setRequestId('req-123');
        $auditContext->setOrigin(AuditContext::ORIGIN_HTTP);
        $auditContext->setClientIp('203.0.113.50');
        $auditContext->setUserAgent('PHPUnit');

        $this->logger($auditContext)->log($actor, $import);

        $entries = $this->downloadEntries();
        self::assertCount(1, $entries);
        $entry = $entries[0];
        self::assertSame($actor->getId(), $entry->getActor()?->getId());
        self::assertSame('2026-03-15 10:00:00', $entry->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertSame('req-123', $entry->getRequestId());
        self::assertSame(AuditContext::ORIGIN_HTTP, $entry->getOrigin());
        self::assertSame(Import::class, $entry->getEntityClass());
        self::assertSame((string) $import->getId(), $entry->getEntityId());
        $metadata = $entry->getMetadata() ?? [];
        self::assertSame(ImportSourceDownloadAuditLogger::INTENT, $metadata['intent'] ?? null);
        self::assertSame($import->getId(), $metadata['import_id'] ?? null);
        self::assertSame('203.0.113.50', $metadata['clientIp'] ?? null);
        self::assertSame('PHPUnit', $metadata['userAgent'] ?? null);
    }

    public function testLogThrowsWhenImportHasNoIdAndWritesNothing(): void
    {
        $actor = UserFactory::createOne();
        $logger = $this->logger(new AuditContext());

        try {
            $logger->log($actor, new Import());
            self::fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('Cannot audit download for an Import without an ID.', $e->getMessage());
        }

        self::assertSame([], $this->downloadEntries());
    }

    private function logger(AuditContext $auditContext): ImportSourceDownloadAuditLogger
    {
        return new ImportSourceDownloadAuditLogger(
            self::getContainer()->get(EntityManagerInterface::class),
            $auditContext,
            new MockClock('2026-03-15 10:00:00'),
        );
    }

    /**
     * @return list<AuditEntry>
     */
    private function downloadEntries(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        return array_values($entityManager->getRepository(AuditEntry::class)->findBy(['action' => ImportSourceDownloadAuditLogger::ACTION]));
    }
}
