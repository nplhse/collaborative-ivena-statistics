<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\Page;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\UX\Icons\Exception\IconNotFoundException;
use Symfony\UX\Icons\IconRendererInterface;

/**
 * The SVG of an installed icon for the preview next to the content icon select (#2569). Besides the catalog this
 * covers stored icons outside of it.
 */
#[IsGranted('ROLE_ADMIN')]
final readonly class ContentIconController
{
    public function __construct(private IconRendererInterface $iconRenderer)
    {
    }

    #[Route('/admin/content-icons/{icon}', name: 'admin_content_icon', requirements: ['icon' => '[a-z0-9-]+:[a-z0-9-]+'], methods: ['GET'])]
    public function __invoke(string $icon): Response
    {
        try {
            $svg = $this->iconRenderer->renderIcon($icon, ['xmlns' => 'http://www.w3.org/2000/svg']);
        } catch (IconNotFoundException $exception) {
            throw new NotFoundHttpException(message: $exception->getMessage(), previous: $exception);
        }

        $response = new Response($svg);
        $response->headers->set('Content-Type', 'image/svg+xml');
        $response->setPrivate();
        $response->setMaxAge(86400);

        return $response;
    }
}
