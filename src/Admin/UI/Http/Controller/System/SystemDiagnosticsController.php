<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\System;

use App\Admin\Application\Diagnostics\SystemDiagnostics;
use App\Admin\Application\Service\OperationalDashboardService;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * System diagnostics (#2666): whether the technical basis is in order, without SSH access. Read-only.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/operations/system-diagnostics', name: 'operations_system_diagnostics')]
final class SystemDiagnosticsController extends AbstractController
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly SystemDiagnostics $diagnostics,
        private readonly OperationalDashboardService $operationalDashboardService,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(): Response
    {
        return $this->render('@Admin/operations/system_diagnostics/index.html.twig', [
            'sections' => $this->diagnostics->sections(),
            'ops_health' => $this->operationalDashboardService->getHealthStatus(),
            'schema_url' => $this->adminUrlGenerator->setRoute('app_admin_dashboard_operations_system_diagnostics_schema')->generateUrl(),
        ]);
    }

    /** The schema comparison can take seconds, so the page loads it on its own. */
    #[AdminRoute(path: '/schema', name: 'schema', options: ['methods' => ['GET']])]
    public function schema(): Response
    {
        return $this->render('@Admin/operations/system_diagnostics/_schema.html.twig', [
            'item' => $this->diagnostics->schema(),
        ]);
    }
}
