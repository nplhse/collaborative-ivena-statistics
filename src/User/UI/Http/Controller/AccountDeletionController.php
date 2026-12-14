<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\User\Application\AccountRemoval\AccountRemovalFailedException;
use App\User\Application\AccountRemoval\AccountRemovalRefusedException;
use App\User\Application\AccountRemoval\AccountRemovalTrigger;
use App\User\Application\Reauthentication\CurrentCredentialCheck;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\AccountRemoval\AccountRemover;
use App\User\UI\Form\SettingsAccountDeletionType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Delete account" in the account settings (#1575, ADR 052): the person removes their own account at once. They confirm
 * with the current password, a code of the second factor when it is switched on, and the typed username. The owner of
 * a hospital and the last administrator are refused, with nothing changed. After the removal the session ends.
 */
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class AccountDeletionController extends AbstractController
{
    /** @psalm-suppress PossiblyUnusedMethod Wired by the container. */
    public function __construct(
        private readonly AccountRemover $accountRemover,
        private readonly CurrentCredentialCheck $credentialCheck,
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings/account/delete', name: 'app_settings_account_delete', methods: ['GET', 'POST'])]
    public function __invoke(Request $request, #[CurrentUser] User $user): Response
    {
        $form = $this->createForm(SettingsAccountDeletionType::class, null, [
            'username' => (string) $user->getUsername(),
            'two_factor' => $user->isTotpAuthenticationEnabled(),
        ]);
        $refusal = null;

        try {
            // A refused account sees the reason and no form; a submitted form is not even read.
            $this->accountRemover->assertRemovable($user);
            $form->handleRequest($request);

            if ($form->isSubmitted() && $form->isValid() && $this->confirmed($form, $user)) {
                $this->accountRemover->remove($user, AccountRemovalTrigger::Self, $user);

                // The account has no usable sign-in any more; end this session and its remember-me cookie as well.
                $this->security->logout(false);
                $this->addFlash('success', new TranslatableMessage('flash.settings.account_deletion.done', domain: 'user'));

                return $this->redirectToRoute('app_default');
            }
        } catch (AccountRemovalRefusedException $exception) {
            $refusal = $exception->selfMessage();
        } catch (AccountRemovalFailedException) {
            $this->addFlash('danger', new TranslatableMessage('flash.settings.account_deletion.failed', domain: 'user'));

            return $this->redirectToRoute('app_settings_account_delete');
        }

        $status = $form->isSubmitted() && !$refusal instanceof TranslatableMessage
            ? Response::HTTP_UNPROCESSABLE_ENTITY
            : Response::HTTP_OK;

        return $this->render('@User/settings/account_deletion.html.twig', [
            'deletionForm' => $form,
            'refusal' => $refusal,
        ], new Response(status: $status));
    }

    /**
     * Within the rate limit, the password, the code (when the second factor is on) and the username are right. A wrong
     * value adds an error to its field.
     *
     * @param FormInterface<array<string, mixed>|null> $form
     */
    private function confirmed(FormInterface $form, User $user): bool
    {
        $password = $form->get('currentPassword')->getData();
        $code = $form->has('code') ? $form->get('code')->getData() : null;
        $credentials = $this->credentialCheck->check($user, \is_string($password) ? $password : null, \is_string($code) ? $code : null);
        if ($credentials->tooManyAttempts) {
            $form->addError(new FormError($this->translator->trans('account_deletion.error.too_many_attempts', domain: 'user')));

            return false;
        }

        $confirmed = $credentials->isConfirmed();

        if (!$credentials->passwordValid) {
            $form->get('currentPassword')->addError(new FormError($this->translator->trans('account_deletion.error.password', domain: 'user')));
        }

        if ($form->has('code') && !$credentials->codeValid) {
            $form->get('code')->addError(new FormError($this->translator->trans('account_deletion.error.code', domain: 'user')));
        }

        if (trim((string) $form->get('confirmUsername')->getData()) !== $user->getUsername()) {
            $form->get('confirmUsername')->addError(new FormError($this->translator->trans('account_deletion.error.username', domain: 'user')));
            $confirmed = false;
        }

        return $confirmed;
    }
}
