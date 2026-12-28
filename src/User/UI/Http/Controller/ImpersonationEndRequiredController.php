<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\User\Infrastructure\Security\TwoFactor\RequireTwoFactorListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `RequireTwoFactorListener` sends an impersonating administrator without two-factor authentication here (#1689). The
 * impersonation ends only with a POST (#2572), so the page offers the button; the listener then sends the administrator
 * to the setup.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ImpersonationEndRequiredController extends AbstractController
{
    #[Route('/impersonation/end-required', name: RequireTwoFactorListener::END_IMPERSONATION_ROUTE, methods: [Request::METHOD_GET])]
    public function __invoke(): Response
    {
        if (!$this->isGranted('IS_IMPERSONATOR')) {
            return $this->redirectToRoute('app_default');
        }

        return $this->render('@User/security/impersonation_end_required.html.twig');
    }
}
