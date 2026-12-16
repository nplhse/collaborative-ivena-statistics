<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Monitoring\Metrics\MetricCatalog;
use App\Shared\Infrastructure\Monitoring\Metrics\OperationalMetrics;
use App\User\Application\Contract\LoginFailureRecorderInterface;
use App\User\Domain\Enum\LoginFailureKind;
use App\User\Infrastructure\Security\AccountLock\AccountLockedException;
use Psr\Log\LoggerInterface;
use Scheb\TwoFactorBundle\Security\Http\Authenticator\Passport\Credentials\TwoFactorCodeCredentials;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Logs every failed sign-in and records it for the daily counters (#1487).
 *
 * @psalm-suppress UnusedClass
 */
final readonly class LoginFailureSubscriber
{
    public function __construct(
        #[\Symfony\Component\DependencyInjection\Attribute\Autowire(service: 'monolog.logger.security')]
        private LoggerInterface $logger,
        private LoginFailureRecorderInterface $recorder,
        private KeyedHash $keyedHash,
        private ?OperationalMetrics $metrics = null,
    ) {
    }

    #[AsEventListener]
    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $request = $event->getRequest();
        $username = $this->resolveAttemptedUsername($request, $event->getPassport());
        $exception = $event->getException();

        $this->logger->warning('security.login.failure', [
            'username_hash' => '' !== $username ? $this->keyedHash->of('identifier', mb_strtolower($username)) : null,
            'client_ip_hash' => $this->keyedHash->ofIp($request->getClientIp()),
            'user_agent' => $request->headers->get('User-Agent'),
            'exception' => $exception::class,
        ]);

        $refused = $exception instanceof TooManyLoginAttemptsAuthenticationException || $exception instanceof AccountLockedException;
        // The reason only (#974): never the username or whether the account exists.
        $this->metrics?->count(MetricCatalog::SECURITY_LOGIN_FAILED, ['reason' => match (true) {
            $exception instanceof TooManyLoginAttemptsAuthenticationException => 'throttled',
            $exception instanceof AccountLockedException => 'locked',
            $exception instanceof BadCredentialsException => 'invalid_credentials',
            default => 'other',
        }]);
        $this->recorder->record(
            $refused ? LoginFailureKind::Refused : LoginFailureKind::Failure,
            '' !== $username ? $username : null,
            $request->getClientIp(),
        );
    }

    private function resolveAttemptedUsername(Request $request, ?Passport $passport): string
    {
        $username = $request->request->getString('_username');
        if ('' !== $username) {
            return $username;
        }

        $login = $request->request->all('login');
        $formUsername = $login['username'] ?? '';
        if (\is_string($formUsername) && '' !== $formUsername) {
            return $formUsername;
        }

        if ($passport instanceof Passport) {
            // A wrong two-factor code: since scheb/2fa-bundle 8.10 the user badge carries a keyed hash for the
            // throttling, not the username, so the username comes from the token of the pending sign-in.
            $twoFactorCredentials = $passport->getBadge(TwoFactorCodeCredentials::class);
            if ($twoFactorCredentials instanceof TwoFactorCodeCredentials) {
                return $twoFactorCredentials->getTwoFactorToken()->getUserIdentifier();
            }

            $userBadge = $passport->getBadge(UserBadge::class);
            if ($userBadge instanceof UserBadge) {
                return $userBadge->getUserIdentifier();
            }
        }

        return '';
    }
}
