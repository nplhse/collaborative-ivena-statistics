<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Controller;

use App\Shared\Application\Health\HealthCheckService;
use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class HealthCheckController
{
    public function __construct(
        private HealthCheckService $healthCheckService,
        private MaintenanceMode $maintenanceMode,
    ) {
    }

    /**
     * Stateless (#1685): monitoring sends no cookies, and the cookie consent and analytics listeners skip stateless
     * routes, so nothing before the controller reads the database. With the database down it still answers its 503.
     */
    #[Route('/health', name: 'app_health', methods: [Request::METHOD_GET], stateless: true)]
    public function __invoke(): JsonResponse
    {
        $report = $this->healthCheckService->check();
        $payload = $report->toPublicArray();

        // A planned maintenance answers 503 like the pages users get, so the uptime monitor does not report normal
        // operation; the status tells it apart from an outage (#2588, ADR 056).
        if ($this->maintenanceMode->isEnabled()) {
            $payload['status'] = 'maintenance';

            return new JsonResponse($payload, Response::HTTP_SERVICE_UNAVAILABLE, [
                'Retry-After' => (string) MaintenanceMode::RETRY_AFTER_SECONDS,
            ]);
        }

        return new JsonResponse($payload, $report->httpStatusCode());
    }
}
