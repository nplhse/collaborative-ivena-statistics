<?php

declare(strict_types=1);

namespace App\User\UI\Http\Controller;

use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Mail\TransactionalMailer;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Domain\Entity\User;
use App\User\Domain\Validator\UserUsernameConstraints;
use App\User\Infrastructure\Security\LoginLinkAccounts;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * Sign-in with a one-time link sent by email (#1355). Requesting a link always ends on the same page, whether or not
 * a mail was sent, so the form reveals nothing about accounts. The link itself opens a confirmation page; the firewall
 * (`login_link` in `security.yaml`) signs in only on its POST.
 */
final class LoginLinkController extends AbstractController
{
    /** Must match `login_link.lifetime` in `config/packages/security.yaml`. */
    public const int LIFETIME_MINUTES = 15;

    public function __construct(
        private readonly LoginLinkAccounts $accounts,
        private readonly LoginLinkHandlerInterface $loginLinkHandler,
        private readonly TransactionalMailer $transactionalMailer,
        private readonly LocaleResolver $localeResolver,
        private readonly CookieConsentService $cookieConsentService,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $logger,
        private readonly KeyedHash $keyedHash,
        private readonly ?OperationalMetrics $metrics = null,
    ) {
    }

    /**
     * Takes the request from its own form (`identifier`) and from the second button of the login form, which posts
     * `login[username]`.
     */
    #[Route('/login/link', name: 'app_login_link_request', methods: ['GET', 'POST'])]
    public function request(
        Request $request,
        #[Autowire(service: 'limiter.login_link_request')]
        RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.login_link_request_identifier')]
        RateLimiterFactory $identifierLimiter,
    ): Response {
        if ($this->getUser() instanceof User) {
            return $this->redirectToRoute('app_default');
        }

        if (!$request->isMethod(Request::METHOD_POST)) {
            return $this->render('@User/security/login_link_request.html.twig', [
                'identifier' => $request->query->getString('identifier'),
            ]);
        }

        if (!$this->isCsrfTokenValid('login_link_request', $request->request->getString('_link_csrf_token'))) {
            throw $this->createAccessDeniedException('flash.security.invalid_csrf');
        }

        $identifier = $this->identifierFrom($request);
        if ('' === $identifier) {
            return $this->redirectToRoute('app_login_link_request');
        }

        $ipAccepted = $ipLimiter->create($this->keyedHash->ofIp($request->getClientIp()))->consume()->isAccepted();
        $identifierAccepted = $identifierLimiter->create($this->keyedHash->of('identifier', mb_strtolower($identifier)))->consume()->isAccepted();
        if (!$ipAccepted || !$identifierAccepted) {
            $this->metrics?->count(MetricCatalog::SECURITY_RATE_LIMITED, ['limiter' => $ipAccepted ? 'login_link_request_identifier' : 'login_link_request']);
            $this->logger->warning('security.login_link.rate_limited', [
                'identifier_hash' => $this->keyedHash->of('identifier', mb_strtolower($identifier)),
                'client_ip_hash' => $this->keyedHash->ofIp($request->getClientIp()),
            ]);

            return $this->redirectToRoute('app_login_link_sent');
        }

        $user = $this->accounts->recipient($identifier);
        if ($user instanceof User) {
            $loginLink = $this->loginLinkHandler->createLoginLink($user, $request);
            $this->transactionalMailer->sendLoginLinkEmail(
                (string) $user->getEmail(),
                $loginLink->getUrl(),
                self::LIFETIME_MINUTES,
                $this->localeResolver->resolveForUser($user),
            );
        }

        return $this->redirectToRoute('app_login_link_sent');
    }

    #[Route('/login/link/sent', name: 'app_login_link_sent', methods: ['GET'])]
    public function sent(): Response
    {
        return $this->render('@User/security/login_link_sent.html.twig', [
            'lifetimeMinutes' => self::LIFETIME_MINUTES,
        ]);
    }

    /**
     * GET shows the confirmation page; the POST of that page is handled by the firewall (`check_post_only`).
     */
    #[Route('/login/link/check', name: 'app_login_link_check', methods: ['GET', 'POST'])]
    public function check(Request $request): Response
    {
        $user = $request->query->getString('user');
        $expires = $request->query->getString('expires');
        $hash = $request->query->getString('hash');
        if (in_array('', [$user, $expires, $hash], true)) {
            return $this->redirectToRoute('app_login');
        }

        $consent = $this->cookieConsentService->resolveForRequest($request, null);

        return $this->render('@User/security/login_link_confirm.html.twig', [
            'username' => $user,
            'expires' => $expires,
            'hash' => $hash,
            'account' => $this->accounts->ofValidLink($user, $expires, $hash),
            'hasConsentDecision' => $consent->getDecidedAt() instanceof \DateTimeImmutable,
        ]);
    }

    private function identifierFrom(Request $request): string
    {
        $identifier = $request->request->getString('identifier');
        if ('' === $identifier) {
            $login = $request->request->all('login');
            $identifier = \is_string($login['username'] ?? null) ? $login['username'] : '';
        }

        return UserUsernameConstraints::trim($identifier);
    }
}
