<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\Shared\Domain\DatabaseId;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Security\EmailVerifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;

/**
 * The link sent to a new address (#2712, `SettingsController::email()`). Like the registration link it works without
 * a session: the signature names the account and the pending address.
 */
final class EmailChangeController extends AbstractController
{
    public function __construct(
        private readonly EmailVerifier $emailVerifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditContext $auditContext,
    ) {
    }

    #[Route('/verify/email-change', name: EmailVerifier::EMAIL_CHANGE_ROUTE, methods: ['GET'])]
    public function confirm(Request $request): RedirectResponse
    {
        $id = DatabaseId::fromInput($request->query->get('id'));
        $user = null !== $id ? $this->entityManager->getRepository(User::class)->find($id) : null;
        if (!$user instanceof User) {
            throw $this->createNotFoundException('No account for this email change link.');
        }

        try {
            $this->emailVerifier->handleEmailChangeConfirmation($request, $user);
        } catch (VerifyEmailExceptionInterface $exception) {
            $this->addFlash('danger', new TranslatableMessage($exception->getReason(), domain: 'VerifyEmailBundle'));

            return $this->redirectToRoute('app_settings_email');
        }

        $pendingEmail = (string) $user->getPendingEmail();
        $owner = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $pendingEmail]);
        if ($owner instanceof User && $owner !== $user) {
            // The pending address stays, so the settings page still shows which address was refused.
            $this->addFlash('danger', new TranslatableMessage('flash.settings.email.change_taken', ['email' => $pendingEmail], 'user'));

            return $this->redirectToRoute('app_settings_email');
        }

        $user->confirmEmailChange();
        $this->auditContext->beginIntent('user.settings.email_changed', []);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }

        $this->addFlash('success', new TranslatableMessage('flash.settings.email.change_confirmed', ['email' => $pendingEmail], 'user'));

        return $this->redirectToRoute('app_settings_account');
    }
}
