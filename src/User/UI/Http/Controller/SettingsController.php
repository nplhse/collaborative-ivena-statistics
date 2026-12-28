<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Application\Locale\SupportedLocales;
use App\Shared\Application\Locale\UserLocalePreferenceUpdater;
use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Audit\AuditContext;
use App\User\Domain\Entity\User;
use App\User\Domain\Security\UserRole;
use App\User\Infrastructure\Query\TwoFactorRecommendationQuery;
use App\User\Infrastructure\Security\EmailVerifier;
use App\User\Infrastructure\Security\TwoFactor\TwoFactorAvailability;
use App\User\UI\Form\ForceChangePasswordType;
use App\User\UI\Form\SettingsEmailType;
use App\User\UI\Form\SettingsLocaleType;
use App\User\UI\Form\SettingsPasswordType;
use App\User\UI\Form\SettingsProfileType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\RateLimit;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class SettingsController extends AbstractController
{
    public function __construct(
        private readonly EmailVerifier $emailVerifier,
        private readonly EntityManagerInterface $entityManager,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditContext $auditContext,
        private readonly UserLocalePreferenceUpdater $userLocalePreferenceUpdater,
        private readonly LocaleResolver $localeResolver,
        private readonly TwoFactorAvailability $twoFactorAvailability,
        private readonly TwoFactorRecommendationQuery $twoFactorRecommendation,
        private readonly KeyedHash $keyedHash,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings', name: 'app_settings_index', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->requireUser();

        return $this->render('@User/settings/index.html.twig', [
            // Administrators only (#1508): the two-factor tile says it is recommended.
            'twoFactorRecommended' => $this->twoFactorAvailability->isAvailable()
                && !$user->isTotpAuthenticationEnabled()
                && $this->twoFactorRecommendation->isRecommendedFor($user),
        ]);
    }

    #[Route('/settings/account', name: 'app_settings_account', methods: ['GET', 'POST'])]
    public function account(Request $request): Response
    {
        $user = $this->requireUser();
        $automaticDefaultLocale = $this->localeResolver->resolveAutomaticDefault($request);

        $currentLocale = $user->hasExplicitLocale()
            ? (string) $user->getLocale()
            : $automaticDefaultLocale;
        if (!SupportedLocales::isSupported($currentLocale)) {
            $currentLocale = SupportedLocales::DEFAULT;
        }

        $profileForm = $this->createForm(SettingsProfileType::class, ['displayName' => $user->getDisplayName()]);
        $profileForm->handleRequest($request);

        if ($profileForm->isSubmitted() && $profileForm->isValid()) {
            /** @var array{displayName: ?string} $data */
            $data = $profileForm->getData();
            $user->setDisplayName($data['displayName']);

            $this->auditContext->beginIntent('user.settings.profile_updated', []);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }

            $this->addFlash('success', new TranslatableMessage('flash.settings.profile.updated', domain: 'user'));

            return $this->redirectToRoute('app_settings_account');
        }

        $localeForm = $this->createForm(SettingsLocaleType::class, ['locale' => $currentLocale], [
            'automatic_default_locale' => $automaticDefaultLocale,
        ]);
        $localeForm->handleRequest($request);

        if ($localeForm->isSubmitted() && $localeForm->isValid()) {
            /** @var array{locale: string} $data */
            $data = $localeForm->getData();

            $this->auditContext->beginIntent('user.settings.locale_updated', []);
            try {
                $cookie = $this->userLocalePreferenceUpdater->update($user, $data['locale'], $request);
            } finally {
                $this->auditContext->endIntent();
            }

            $this->addFlash('success', new TranslatableMessage('flash.settings.locale.updated', domain: 'user'));

            $response = $this->redirectToRoute('app_settings_account');
            $response->headers->setCookie($cookie);

            return $response;
        }

        return $this->render('@User/settings/account.html.twig', [
            'profileForm' => $profileForm,
            'localeForm' => $localeForm,
        ]);
    }

    #[Route('/settings/email/resend-verification', name: 'app_settings_resend_verification', methods: ['POST'])]
    public function resendVerification(
        Request $request,
        #[Autowire(service: 'limiter.verify_email_resend')] RateLimiterFactory $verifyEmailResendLimiter,
    ): RedirectResponse {
        $user = $this->requireUser();

        if (!$this->isCsrfTokenValid('resend_verification_email', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('flash.security.invalid_csrf');
        }

        if ($user->isVerified()) {
            $this->addFlash('info', new TranslatableMessage('flash.settings.email.already_verified', domain: 'user'));

            return $this->redirectToRoute('app_settings_account');
        }

        // Per account and address, without the IP address (#1982).
        $limiterKey = sprintf(
            'verify_email_resend_%d_%s',
            (int) $user->getId(),
            $this->keyedHash->of('email', mb_strtolower((string) $user->getEmail())),
        );
        $limit = $verifyEmailResendLimiter->create($limiterKey)->consume(1);

        if (!$limit->isAccepted()) {
            $this->addFlash('warning', new TranslatableMessage('flash.settings.email.resend_rate_limited', domain: 'user'));

            return $this->redirectToRoute('app_settings_account');
        }

        $this->emailVerifier->sendEmailConfirmation('app_verify_email', $user);
        $this->addFlash('success', new TranslatableMessage('flash.settings.email.verification_resent', domain: 'user'));

        return $this->redirectToRoute('app_settings_account');
    }

    /**
     * "Sign-in & security" (#1508): the status of the password, the login link and two-factor authentication, each
     * with a link to its own page.
     */
    #[Route('/settings/security', name: 'app_settings_security', methods: ['GET'])]
    public function security(): Response
    {
        $user = $this->requireUser();
        $twoFactorAvailable = $this->twoFactorAvailability->isAvailable();

        return $this->render('@User/settings/security.html.twig', [
            'loginLinkAvailable' => !$this->isGranted(UserRole::ADMIN),
            'twoFactorAvailable' => $twoFactorAvailable,
            'twoFactorRecommended' => $twoFactorAvailable
                && !$user->isTotpAuthenticationEnabled()
                && $this->twoFactorRecommendation->isRecommendedFor($user),
        ]);
    }

    /**
     * The login link page (#1355, #1508): its status and the switch. Not offered to administrators; they sign in with
     * their password only.
     */
    #[Route('/settings/login-link', name: 'app_settings_login_link_show', methods: ['GET'])]
    public function loginLinkSettings(): Response
    {
        $this->requireUser();
        if ($this->isGranted(UserRole::ADMIN)) {
            throw $this->createNotFoundException('Administrators sign in with their password only.');
        }

        return $this->render('@User/settings/login_link.html.twig');
    }

    /**
     * Opt-in for the login link (#1355). Not offered to administrators; they sign in with their password only.
     */
    #[Route('/settings/login-link', name: 'app_settings_login_link', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function loginLink(Request $request): RedirectResponse
    {
        $user = $this->requireUser();

        if (!$this->isCsrfTokenValid('settings_login_link', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('flash.security.invalid_csrf');
        }

        if ($this->isGranted(UserRole::ADMIN)) {
            throw $this->createAccessDeniedException('Administrators sign in with their password only.');
        }

        $enabled = '1' === $request->request->getString('enabled');
        if ($enabled !== $user->isLoginLinkEnabled()) {
            $user->setLoginLinkEnabled($enabled);
            $this->auditContext->beginIntent('user.settings.login_link_changed', []);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }
        }

        $this->addFlash('success', new TranslatableMessage(
            $enabled ? 'flash.settings.login_link.enabled' : 'flash.settings.login_link.disabled',
            domain: 'user',
        ));

        return $this->redirectToRoute('app_settings_login_link_show');
    }

    /**
     * A new address is kept as pending until the link sent to it is opened (#2712, `EmailChangeController`); the
     * current address keeps working for sign-in and mail, and it is told about the change.
     */
    #[Route('/settings/email', name: 'app_settings_email')]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    #[RateLimit('email_change', key: new Expression('"email_change_" ~ args["user"].getId()'), methods: ['POST'])]
    public function email(Request $request, #[CurrentUser] User $user, ?RateLimitExceededException $rateLimited = null): Response
    {
        if ($rateLimited instanceof RateLimitExceededException) {
            return $this->emailChangeRateLimited();
        }

        $form = $this->createForm(SettingsEmailType::class, [
            'email' => $user->getEmail(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{email: string} $data */
            $data = $form->getData();

            $newEmail = mb_strtolower(trim($data['email']));
            if ($newEmail !== $user->getEmail() && $this->isEmailOfAnotherAccount($newEmail, $user)) {
                $form->get('email')->addError(new FormError($this->translator->trans('validation.settings.email_taken', [], 'user')));

                return $this->render('@User/settings/email.html.twig', ['emailForm' => $form], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
            }

            $hadPendingEmail = null !== $user->getPendingEmail();
            $user->requestEmailChange($newEmail);

            if (null === $user->getPendingEmail()) {
                if ($hadPendingEmail) {
                    $this->flushWithIntent('user.settings.email_change_cancelled');
                    $this->addFlash('success', new TranslatableMessage('flash.settings.email.change_cancelled', domain: 'user'));
                } else {
                    $this->addFlash('info', new TranslatableMessage('flash.settings.email.unchanged', domain: 'user'));
                }

                return $this->redirectToRoute('app_settings_email');
            }

            $this->flushWithIntent('user.settings.email_change_requested');
            $this->emailVerifier->sendEmailChangeConfirmation($user);
            $this->emailVerifier->sendEmailChangeNotice($user);

            $this->addFlash('success', new TranslatableMessage('flash.settings.email.change_requested', ['email' => $newEmail], 'user'));

            return $this->redirectToRoute('app_settings_email');
        }

        return $this->render('@User/settings/email.html.twig', [
            'emailForm' => $form,
        ]);
    }

    #[Route('/settings/email/resend', name: 'app_settings_email_resend', methods: ['POST'])]
    #[RateLimit('email_change', key: new Expression('"email_change_" ~ args["user"].getId()'))]
    public function resendEmailChange(Request $request, #[CurrentUser] User $user, ?RateLimitExceededException $rateLimited = null): RedirectResponse
    {
        if ($rateLimited instanceof RateLimitExceededException) {
            return $this->emailChangeRateLimited();
        }

        if (!$this->isCsrfTokenValid('resend_email_change', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('flash.security.invalid_csrf');
        }

        $pendingEmail = $user->getPendingEmail();
        if (null === $pendingEmail) {
            return $this->redirectToRoute('app_settings_email');
        }

        $this->emailVerifier->sendEmailChangeConfirmation($user);
        $this->addFlash('success', new TranslatableMessage('flash.settings.email.change_link_resent', ['email' => $pendingEmail], 'user'));

        return $this->redirectToRoute('app_settings_email');
    }

    #[Route('/settings/email/cancel', name: 'app_settings_email_cancel', methods: ['POST'])]
    public function cancelEmailChange(Request $request): RedirectResponse
    {
        $user = $this->requireUser();

        if (!$this->isCsrfTokenValid('cancel_email_change', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('flash.security.invalid_csrf');
        }

        if (null !== $user->getPendingEmail()) {
            $user->cancelEmailChange();
            $this->flushWithIntent('user.settings.email_change_cancelled');
        }

        $this->addFlash('success', new TranslatableMessage('flash.settings.email.change_cancelled', domain: 'user'));

        return $this->redirectToRoute('app_settings_email');
    }

    #[Route('/settings/password', name: 'app_settings_password')]
    #[IsGranted('IS_AUTHENTICATED_RECENTLY')]
    public function password(
        Request $request,
    ): Response {
        $user = $this->requireUser();

        $form = $this->createForm(SettingsPasswordType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $currentPassword = $form->get('currentPassword')->getData();
            if (!\is_string($currentPassword) || !$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
                $this->addFlash('danger', new TranslatableMessage('flash.settings.password.current_invalid', domain: 'user'));

                return $this->redirectToRoute('app_settings_password');
            }

            $plainPassword = $form->get('plainPassword')->getData();
            if (!\is_string($plainPassword) || '' === $plainPassword) {
                throw new \LogicException('Password form did not provide a new password.');
            }

            $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
            $user->setCredentialsExpired(false);
            $this->auditContext->beginIntent('user.settings.password_changed', []);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }

            $this->addFlash('success', new TranslatableMessage('flash.settings.password.updated', domain: 'user'));

            return $this->redirectToRoute('app_settings_account');
        }

        return $this->render('@User/settings/password.html.twig', [
            'passwordForm' => $form,
        ]);
    }

    #[Route('/settings/force-password-change', name: 'app_force_change_password')]
    #[IsGranted('IS_AUTHENTICATED_FULLY')]
    public function forceChangePassword(
        Request $request,
    ): Response {
        $user = $this->requireUser();
        // This form does not ask for the current password, so it is only for passwords marked as expired (#3290).
        if (!$user->isCredentialsExpired()) {
            return $this->redirectToRoute('app_settings_password');
        }

        $form = $this->createForm(ForceChangePasswordType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();
            if (!\is_string($plainPassword) || '' === $plainPassword) {
                throw new \LogicException('Forced password form did not provide a new password.');
            }

            $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
            $user->setCredentialsExpired(false);
            $this->auditContext->beginIntent('user.settings.forced_password_changed', []);
            try {
                $this->entityManager->flush();
            } finally {
                $this->auditContext->endIntent();
            }

            $this->addFlash('success', new TranslatableMessage('flash.settings.password.updated', domain: 'user'));

            return $this->redirectToRoute('app_default');
        }

        return $this->render('@User/settings/force_password_change.html.twig', [
            'passwordForm' => $form,
        ]);
    }

    /**
     * The email change form and the resend of its link share one limit per account (#2786), because both send mails.
     */
    private function emailChangeRateLimited(): RedirectResponse
    {
        $this->addFlash('warning', new TranslatableMessage('flash.settings.email.resend_rate_limited', domain: 'user'));

        return $this->redirectToRoute('app_settings_email');
    }

    private function isEmailOfAnotherAccount(string $email, User $user): bool
    {
        $owner = $this->entityManager->getRepository(User::class)->findOneBy(['email' => $email]);

        return $owner instanceof User && $owner !== $user;
    }

    private function flushWithIntent(string $intent): void
    {
        $this->auditContext->beginIntent($intent, []);
        try {
            $this->entityManager->flush();
        } finally {
            $this->auditContext->endIntent();
        }
    }

    private function requireUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('Authenticated user required.');
        }

        return $user;
    }
}
