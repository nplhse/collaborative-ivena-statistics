<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\UI\Http\SafeRedirectTargetResolver;
use App\User\Domain\Entity\User;
use App\User\Infrastructure\Repository\UserRepository;
use App\User\UI\Form\LoginType;
use App\User\UI\Http\DTO\LoginTypeDTO;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\AuthenticationMethodBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\BadgeInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * The sign-in form, and the re-authentication of a signed-in user (#2455): an action that needs
 * `IS_AUTHENTICATED_RECENTLY` sends a remembered session or a sign-in older than the recent lifetime back to `/login`,
 * which then asks only for the password of the signed-in account. Accounts with two-factor authentication enter their
 * code again afterwards.
 *
 * @psalm-suppress UnusedClass
 */
final class LoginFormAuthenticator extends AbstractLoginFormAuthenticator implements ReAuthenticationEntryPointInterface
{
    use TargetPathTrait;

    private const string LOGIN_ROUTE = 'app_login';

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly FormFactoryInterface $formFactory,
        private readonly CookieConsentService $cookieConsentService,
        private readonly UserRepository $userRepository,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly Security $security,
        private readonly SafeRedirectTargetResolver $safeRedirectTarget,
    ) {
    }

    #[\Override]
    public function authenticate(Request $request): Passport
    {
        $signedInIdentifier = $this->signedInUserIdentifier();
        $form = $this->formFactory->create(LoginType::class, null, ['re_authentication' => null !== $signedInIdentifier]);
        $form->handleRequest($request);

        /** @var LoginTypeDTO $loginTypeDTO */
        $loginTypeDTO = $form->getData();

        $consent = $this->cookieConsentService->resolveForRequest($request, null);
        if (!$consent->getDecidedAt() instanceof \DateTimeImmutable) {
            throw new CustomUserMessageAuthenticationException('flash.security.cookie_consent_required');
        }

        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $signedInIdentifier ?? $loginTypeDTO->getUsername());

        return new Passport(
            new UserBadge($signedInIdentifier ?? $this->resolveUserIdentifier($loginTypeDTO->getUsername())),
            new PasswordCredentials($loginTypeDTO->getPassword()),
            $this->getBadges($request, $loginTypeDTO)
        );
    }

    #[\Override]
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        $user = $token->getUser();
        if ($user instanceof User) {
            $consent = $this->cookieConsentService->resolveForRequest($request, $user);
            $this->cookieConsentService->attachUser($consent, $user);
        }

        if ($user instanceof User && $user->isCredentialsExpired()) {
            return new RedirectResponse($this->urlGenerator->generate('app_force_change_password'));
        }

        $targetPath = $this->getTargetPath($request->getSession(), $firewallName);

        if (null !== $targetPath) {
            return new RedirectResponse($targetPath);
        }

        return new RedirectResponse($this->urlGenerator->generate('app_default'));
    }

    /**
     * Symfony stores the page to return to only for GET requests. A form sent with POST returns to the page it was sent
     * from, where the user sends it again; the POST route itself would answer a GET with 405.
     */
    #[\Override]
    public function startReAuthentication(Request $request, TokenInterface $token): Response
    {
        $firewallName = $this->security->getFirewallConfig($request)?->getName();
        if (!$request->isMethodSafe() && null !== $firewallName) {
            $referer = $this->safeRedirectTarget->resolve($request->headers->get('Referer'), $request, '');
            if ('' !== $referer) {
                $this->saveTargetPath($request->getSession(), $firewallName, $referer);
            } else {
                $this->removeTargetPath($request->getSession(), $firewallName);
            }
        }

        return $this->start($request);
    }

    #[\Override]
    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }

    /**
     * The account of a session that is already signed in. A sign-in that still waits for its second factor is not one:
     * its form is the normal sign-in.
     */
    private function signedInUserIdentifier(): ?string
    {
        $token = $this->tokenStorage->getToken();
        if (!$token instanceof TokenInterface || $token instanceof TwoFactorTokenInterface || !$token->getUser() instanceof User) {
            return null;
        }

        return $token->getUserIdentifier();
    }

    /**
     * Users sign in with their username or their email address (#1355). An email is resolved to the account's username,
     * so the user badge and the login throttling key (IP + identifier) are the same for both forms. Usernames cannot
     * contain "@" (`UserUsernameConstraints::PATTERN`), so an unknown email stays as entered and fails with the generic
     * error like an unknown username.
     */
    private function resolveUserIdentifier(string $identifier): string
    {
        if (!str_contains($identifier, '@')) {
            return $identifier;
        }

        $user = $this->userRepository->findOneBy(['email' => mb_strtolower($identifier)]);

        return $user?->getUserIdentifier() ?? $identifier;
    }

    /**
     * @return BadgeInterface[]
     */
    private function getBadges(Request $request, LoginTypeDTO $loginTypeDTO): array
    {
        $badges = [];
        $badges[] = new CsrfTokenBadge('authenticate', $request->getPayload()->getString('_csrf_token'));
        $badges[] = new AuthenticationMethodBadge(AuthenticationMethod::PASSWORD);

        if ($loginTypeDTO->getRememberMe()) {
            $badges[] = new RememberMeBadge()->enable();
        }

        return $badges;
    }
}
