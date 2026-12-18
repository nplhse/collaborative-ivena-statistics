<?php

declare(strict_types=1);

namespace App\Plugin\UI\Http\Controller;

use App\Plugin\Infrastructure\PluginStatusReader;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Page "Plugins" under System (ADR 057): the installation and integration state of the plugins. Read-only:
 * installing, updating, removing and purging are deployments, not actions of the web interface.
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/operations/plugins', name: 'operations_plugins')]
final class PluginsController extends AbstractController
{
    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly PluginStatusReader $reader,
    ) {
    }

    #[AdminRoute(path: '/', name: 'index', options: ['methods' => ['GET']])]
    public function index(): Response
    {
        return $this->render('@Plugin/plugins/index.html.twig', [
            'status' => $this->reader->read(),
        ]);
    }
}
