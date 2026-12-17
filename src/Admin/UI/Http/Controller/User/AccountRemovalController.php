<?php

declare(strict_types=1);

namespace App\Admin\UI\Http\Controller\User;

use App\User\Application\AccountRemoval\AccountRemovalFailedException;
use App\User\Application\AccountRemoval\AccountRemovalRefusedException;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * Danger action "Remove account" (ADR 052, #553): pseudonymises another person's account after the administrator
 * typed its username. Administrators remove their own account in the account settings (#1575).
 */
#[IsGranted('ROLE_ADMIN')]
#[AdminRoute(path: '/users/account-removal', name: 'user_account_removal')]
final class AccountRemovalController extends AbstractController
{
    public const string ROUTE = 'app_admin_dashboard_user_account_removal_confirm';

    private const string CSRF_TOKEN_ID = 'admin_user_account_removal';

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly AccountRemover $accountRemover,
        private readonly AdminUrlGeneratorInterface $adminUrlGenerator,
    ) {
    }

    #[AdminRoute(path: '/{id}', name: 'confirm', options: ['methods' => ['GET', 'POST'], 'requirements' => ['id' => '\d+']])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function __invoke(int $id, Request $request): Response
    {
        $user = $this->entityManager->find(User::class, $id);
        if (!$user instanceof User || $user->isDeleted()) {
            throw $this->createNotFoundException('User not found.');
        }

        $admin = $this->getUser();
        if (!$admin instanceof User || $admin->getId() === $user->getId()) {
            throw $this->createAccessDeniedException('Administrators remove their own account in the account settings.');
        }

        $refusal = null;
        try {
            $this->accountRemover->assertRemovable($user);
        } catch (AccountRemovalRefusedException $exception) {
            $refusal = $exception->message();
        }

        $username = (string) $user->getUsername();
        $mismatch = false;
        if (!$refusal instanceof TranslatableMessage && $request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Invalid CSRF token.');
            }

            if (trim((string) $request->request->get('confirm_username')) !== $username) {
                $mismatch = true;
            } else {
                try {
                    $this->accountRemover->remove($user, AccountRemovalTrigger::Admin, $admin);
                    $this->addFlash('success', new TranslatableMessage('flash.admin.user.account_removed', ['id' => $id], 'admin'));

                    return $this->redirect($this->adminUrlGenerator
                        ->unsetAll()
                        ->setController(UserCrudController::class)
                        ->setAction(Action::INDEX)
                        ->generateUrl());
                } catch (AccountRemovalRefusedException $exception) {
                    $refusal = $exception->message();
                } catch (AccountRemovalFailedException) {
                    $this->addFlash('danger', new TranslatableMessage('flash.admin.user.account_removal_failed', domain: 'admin'));

                    return $this->redirect($this->adminUrlGenerator
                        ->unsetAll()
                        ->setRoute(self::ROUTE, ['id' => $id])
                        ->generateUrl());
                }
            }
        }

        return $this->render('@Admin/user/account_removal.html.twig', [
            'user' => $user,
            'refusal' => $refusal,
            'mismatch' => $mismatch,
            'csrf_token_id' => self::CSRF_TOKEN_ID,
            'detail_url' => $this->adminUrlGenerator
                ->unsetAll()
                ->setController(UserCrudController::class)
                ->setAction(Action::DETAIL)
                ->setEntityId($id)
                ->generateUrl(),
        ], new Response(status: $mismatch ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }
}
