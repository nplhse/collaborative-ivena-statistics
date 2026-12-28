<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Export;

use App\Shared\Application\Export\CsvStreamExportResponseFactory;
use App\Shared\Application\Export\ExportAuditLogger;
use App\Shared\Application\Export\ExportBlockedException;
use App\Shared\Application\Export\ExporterInterface;
use App\Shared\Application\Export\ExporterRegistry;
use App\Shared\Application\Export\ExportEstimate;
use App\Shared\Application\Export\ExportOrchestrator;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Limits: more than 50 000 rows are blocked, from 40 000 rows on the user is warned.
 */
final class ExportOrchestratorTest extends TestCase
{
    private const string KEY = 'test_export';

    /**
     * Audit log calls as [user, exporter key, hospital ids, filters, row count, blocked, success].
     *
     * @var list<array{User, string, list<int>, array<string, mixed>, int, bool, bool}>
     */
    private array $auditLog = [];

    private User $user;

    private \stdClass $criteria;

    #[\Override]
    protected function setUp(): void
    {
        $this->user = new User();
        $this->criteria = new \stdClass();
    }

    #[DataProvider('rowCounts')]
    public function testEstimateComparesTheRowCountWithTheLimits(int $count, bool $blocked, bool $warn): void
    {
        $orchestrator = $this->orchestrator($this->exporter($count));

        $estimate = $orchestrator->estimate($this->user, self::KEY, $this->criteria);

        self::assertEquals(new ExportEstimate($count, $blocked, $warn, self::KEY), $estimate);
    }

    /**
     * @return iterable<string, array{int, bool, bool}>
     */
    public static function rowCounts(): iterable
    {
        yield 'below the warning' => [39_999, false, false];
        yield 'at the warning' => [40_000, false, true];
        yield 'at the limit' => [50_000, false, true];
        yield 'above the limit' => [50_001, true, false];
    }

    public function testABlockedEstimateIsAudited(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(50_001));

        $orchestrator->estimate($this->user, self::KEY, $this->criteria);

        self::assertSame([[$this->user, self::KEY, [3, 7], ['from' => '2026-01-01'], 50_001, true, false]], $this->auditLog);
    }

    public function testAnAllowedEstimateIsNotAudited(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(50_000));

        $orchestrator->estimate($this->user, self::KEY, $this->criteria);

        self::assertSame([], $this->auditLog);
    }

    public function testEstimateChecksThePermissionFirst(): void
    {
        $orchestrator = $this->orchestrator($this->deniedExporter());

        $this->expectException(AccessDeniedException::class);

        $orchestrator->estimate($this->user, self::KEY, $this->criteria);
    }

    public function testDownloadAboveTheLimitIsBlocked(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(50_001));

        $this->expectException(ExportBlockedException::class);
        $this->expectExceptionMessageIsOrContains('Export "test_export" blocked: 50001 rows exceed the limit of 50000.');

        $orchestrator->download($this->user, self::KEY, $this->criteria);
    }

    public function testABlockedDownloadIsAudited(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(50_001));

        $this->catchBlockedDownload($orchestrator);

        self::assertSame([[$this->user, self::KEY, [3, 7], ['from' => '2026-01-01'], 50_001, true, false]], $this->auditLog);
    }

    public function testDownloadChecksThePermissionFirst(): void
    {
        $orchestrator = $this->orchestrator($this->deniedExporter());

        $this->expectException(AccessDeniedException::class);

        $orchestrator->download($this->user, self::KEY, $this->criteria);
    }

    public function testASuccessfulDownloadIsAudited(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(50_000));

        $orchestrator->download($this->user, self::KEY, $this->criteria);

        self::assertSame([[$this->user, self::KEY, [3, 7], ['from' => '2026-01-01'], 50_000, false, true]], $this->auditLog);
    }

    public function testDownloadNamesTheFileAfterTheExporter(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(2));

        $response = $orchestrator->download($this->user, self::KEY, $this->criteria);

        self::assertSame('attachment; filename=test-export.csv', $response->headers->get('Content-Disposition'));
    }

    public function testDownloadStreamsTheRowsOfTheExporter(): void
    {
        $orchestrator = $this->orchestrator($this->exporter(2));
        $response = $orchestrator->download($this->user, self::KEY, $this->criteria);

        $this->expectOutputString("\xEF\xBB\xBFid\n1\n2\n");

        $response->sendContent();
    }

    private function orchestrator(ExporterInterface $exporter): ExportOrchestrator
    {
        $auditLogger = $this->createStub(ExportAuditLogger::class);
        $auditLogger->method('log')->willReturnCallback(function (User $user, string $key, array $hospitalIds, array $filters, int $count, bool $blocked, bool $success): void {
            $this->auditLog[] = [$user, $key, $hospitalIds, $filters, $count, $blocked, $success];
        });

        return new ExportOrchestrator(new ExporterRegistry([$exporter]), new CsvStreamExportResponseFactory(), $auditLogger);
    }

    private function exporter(int $count): ExporterInterface
    {
        $exporter = $this->createStub(ExporterInterface::class);
        $exporter->method('key')->willReturn(self::KEY);
        $exporter->method('count')->willReturn($count);
        $exporter->method('resolveScopeHospitalIds')->willReturn([3, 7]);
        $exporter->method('serializeCriteria')->willReturn(['from' => '2026-01-01']);
        $exporter->method('buildFilename')->willReturn('test-export.csv');
        $exporter->method('writeCsv')->willReturnCallback(static function (User $user, object $criteria, $stream): int {
            fwrite($stream, "id\n1\n2\n");

            return 2;
        });

        return $exporter;
    }

    private function deniedExporter(): ExporterInterface
    {
        $exporter = $this->createStub(ExporterInterface::class);
        $exporter->method('key')->willReturn(self::KEY);
        $exporter->method('assertCanExport')->willThrowException(new AccessDeniedException());
        $exporter->method('count')->willReturn(1);

        return $exporter;
    }

    private function catchBlockedDownload(ExportOrchestrator $orchestrator): void
    {
        try {
            $orchestrator->download($this->user, self::KEY, $this->criteria);
        } catch (ExportBlockedException) {
            return;
        }

        self::fail('The download was not blocked.');
    }
}
