<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig;

use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Shared\Infrastructure\Monitoring\Tunnel\SentryTunnel;
use App\User\Domain\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/**
 * `sentry_browser_config()`: the settings of the Sentry browser SDK (#974), or null when it must not run. It runs
 * only for signed-in users whose consent covers the browser (performance option under the v3 texts) while Sentry is
 * used. assets/js/monitoring/sentry-browser.js reads them from a meta tag and loads the SDK only then.
 *
 * Nothing in it identifies a request beyond the numeric user id that the consent covers; the route name replaces the
 * URL as the name of the page load.
 *
 * @psalm-suppress UnusedClass Registered through #[AsTwigFunction].
 */
final readonly class SentryBrowserExtension
{
    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        private RequestStack $requestStack,
        private Security $security,
        private SentryTunnel $tunnel,
        private SentryMonitoringSettings $monitoring,
        #[Autowire('%env(default:kernel.environment:SENTRY_ENVIRONMENT)%')]
        private ?string $environment = null,
        #[Autowire('%env(default:app.version:SENTRY_RELEASE)%')]
        private ?string $release = null,
        #[Autowire('%env(float:SENTRY_BROWSER_TRACES_SAMPLE_RATE)%')]
        private float $tracesSampleRate = 0.1,
    ) {
    }

    /**
     * @return array{dsn: string, tunnel: string, environment: string, release: string, tracesSampleRate: float, userId: int, route: string|null}|null
     *
     * @psalm-suppress PossiblyUnusedMethod Called from Twig.
     */
    #[AsTwigFunction('sentry_browser_config')]
    public function config(): ?array
    {
        $request = $this->requestStack->getMainRequest();
        $user = $this->security->getUser();
        $dsn = $this->monitoring->browserDsn();
        $userId = $user instanceof User ? $user->getId() : null;
        if (!$request instanceof Request || null === $dsn || null === $userId || !$this->tunnel->isEnabled()) {
            return null;
        }

        $consent = $request->attributes->get('cookie_consent');
        if (!\is_array($consent) || true !== ($consent['browserMonitoring'] ?? false)) {
            return null;
        }

        $route = $request->attributes->get('_route');

        return [
            'dsn' => $dsn,
            'tunnel' => $request->getBaseUrl().SentryTunnel::TUNNEL_PATH,
            'environment' => (string) $this->environment,
            'release' => (string) $this->release,
            'tracesSampleRate' => max(0.0, min(1.0, $this->tracesSampleRate)),
            'userId' => $userId,
            'route' => \is_string($route) ? $route : null,
        ];
    }
}
