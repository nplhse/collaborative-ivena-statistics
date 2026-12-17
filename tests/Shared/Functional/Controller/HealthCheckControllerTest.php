<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Controller;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Wiring of GET /health: public, slim payload, 503 when a check is unhealthy. How the storage check rates a
 * measurement (fresh, stale, missing, critical) is unit-tested in `StorageHealthCheckTest` (Storage), the
 * aggregation of the checks in `HealthCheckServiceTest` and `HealthCheckReportTest`.
 */
#[ResetDatabase]
final class HealthCheckControllerTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const string NOW = '2026-11-27 10:00:00';

    public function testTheEndpointIsPublicAndShowsOnlyTheStatusAndThePublicChecks(): void
    {
        $client = self::createClient();
        self::mockTime(self::NOW);
        $this->store(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-11-27 09:00:00')));

        $payload = $this->requestHealth($client);

        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'healthy', 'checks' => ['database' => 'ok', 'storage' => 'ok']], $payload);
    }

    public function testAnUnhealthyCheckAnswersWith503WithoutShowingSizes(): void
    {
        $client = self::createClient();
        self::mockTime(self::NOW);
        $this->store(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-11-27 09:00:00'), CapacityLevel::Critical, usedBytes: 10 * 1024 ** 3 - 1));

        $payload = $this->requestHealth($client);

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['status' => 'unhealthy', 'checks' => ['database' => 'ok', 'storage' => 'critical']], $payload);
        self::assertStringNotContainsString('GB', (string) $client->getResponse()->getContent());
    }

    /**
     * A planned maintenance is an outage for the uptime monitor, told apart by its status (#2588, ADR 056).
     */
    public function testDuringAMaintenanceTheEndpointAnswers503WithTheStatusMaintenance(): void
    {
        $client = self::createClient();
        self::mockTime(self::NOW);
        $this->store(StorageMeasurementBuilder::measuredAt(new \DateTimeImmutable('2026-11-27 09:00:00')));
        $maintenance = self::getContainer()->get(MaintenanceMode::class);
        $maintenance->enable();

        try {
            $payload = $this->requestHealth($client);
        } finally {
            $maintenance->disable();
        }

        self::assertResponseStatusCodeSame(503);
        self::assertResponseHeaderSame('Retry-After', '300');
        self::assertSame(['status' => 'maintenance', 'checks' => ['database' => 'ok', 'storage' => 'ok']], $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestHealth(KernelBrowser $client): array
    {
        $client->request(Request::METHOD_GET, '/health');

        $payload = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        /* @var array<string, mixed> $payload */
        return $payload;
    }

    private function store(StorageMeasurement $measurement): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($measurement);
        $entityManager->flush();
    }
}
