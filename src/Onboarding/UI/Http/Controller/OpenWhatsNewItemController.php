<?php

declare(strict_types=1);

namespace App\Onboarding\UI\Http\Controller;

use App\Onboarding\Application\WhatsNew\WhatsNewService;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The action of an item of the "What's new for you" card (#2476): records once that the user opened it and
 * forwards to the item's own page. The target comes from the item, never from the request.
 */
final class OpenWhatsNewItemController extends AbstractController
{
    public const string CSRF_PREFIX = 'whats_new_open_';

    public function __construct(
        private readonly WhatsNewService $whatsNewService,
    ) {
    }

    #[IsGranted('ROLE_USER')]
    #[Route(
        '/whats-new/{releaseKey}/items/{itemKey}/open',
        name: 'app_whats_new_item_open',
        requirements: ['releaseKey' => '[a-z0-9.\-]{1,20}', 'itemKey' => '[a-z0-9_]{1,50}'],
        methods: ['POST'],
    )]
    public function __invoke(string $releaseKey, string $itemKey, Request $request, #[CurrentUser] User $user): RedirectResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_PREFIX.$releaseKey.'_'.$itemKey, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        return $this->redirect($this->whatsNewService->open($user, $releaseKey, $itemKey));
    }
}
