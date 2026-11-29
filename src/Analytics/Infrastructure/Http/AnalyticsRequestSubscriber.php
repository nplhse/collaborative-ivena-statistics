<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Http;

use App\Analytics\Application\RequestTracking\AnalyticsUserKeyGenerator;
use App\Analytics\Application\RequestTracking\CountedAccessClassifier;
use App\Analytics\Application\RequestTracking\FeatureAreaResolver;
use App\Analytics\Application\RequestTracking\RequestAnalyticsRecorder;
use App\Analytics\Application\RequestTracking\UserAgentNormalizer;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\User\Domain\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @psalm-suppress UnusedClass Registered via #[AsEventListener].
 */
final readonly class AnalyticsRequestSubscriber
{
    private const string ATTR_TRACK = '_analytics_track';

    /** Analytics consent resolved on kernel.response, reused on kernel.terminate after the EntityManager clear. */
    private const string ATTR_ANALYTICS_CONSENT = '_analytics_consent';

    /** @psalm-suppress PossiblyUnusedMethod */
    public function __construct(
        private AnalyticsCookieManager $cookieManager,
        private CookieConsentService $cookieConsentService,
        private FeatureAreaResolver $featureAreaResolver,
        private UserAgentNormalizer $userAgentNormalizer,
        private AnalyticsUserKeyGenerator $analyticsUserKeyGenerator,
        private RequestAnalyticsRecorder $recorder,
        private CountedAccessClassifier $countedAccessClassifier,
        private Security $security,
        private LoggerInterface $logger,
        private ManagerRegistry $doctrine,
        private ClockInterface $clock,
    ) {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 0)]
    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (AnalyticsRequestClassification::isSkipped($request)) {
            $request->attributes->set(self::ATTR_TRACK, false);

            return;
        }

        $request->attributes->set(self::ATTR_TRACK, true);
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -64)]
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (true !== $request->attributes->get(self::ATTR_TRACK)) {
            return;
        }

        $analyticsConsent = $this->resolveAnalyticsConsent($request);
        $request->attributes->set(self::ATTR_ANALYTICS_CONSENT, $analyticsConsent);
        $this->cookieManager->applyCookies($request, $event->getResponse(), $analyticsConsent);
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onKernelTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (true !== $request->attributes->get(self::ATTR_TRACK)) {
            return;
        }

        try {
            $em = $this->doctrine->getManager();
            if ($em instanceof EntityManagerInterface && $em->isOpen()) {
                // Terminate must not flush leftover request-scoped entities. A logged-in
                // request can leave an uninitialized User in the unit of work; flushing it
                // violates user.username NOT NULL and closes the EntityManager.
                $em->clear();
            }

            $this->recordRequest($request, $event->getResponse()->getStatusCode());
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to record analytics request.', [
                'exception' => $e,
            ]);
        }
    }

    private function recordRequest(Request $request, int $statusCode): void
    {
        $analyticsConsent = $request->attributes->get(self::ATTR_ANALYTICS_CONSENT);
        if (!\is_bool($analyticsConsent)) {
            $analyticsConsent = $this->resolveAnalyticsConsent($request);
        }

        $keys = $this->cookieManager->resolveKeys($request, $analyticsConsent);

        $securityUser = $this->security->getUser();
        $appUser = $securityUser instanceof User ? $securityUser : null;
        $isAuthenticated = $appUser instanceof User;
        $userRole = $appUser instanceof User ? AnalyticsRequestClassification::primaryRole($appUser->getRoles()) : null;
        $analyticsUserKey = null;
        if ($analyticsConsent && $appUser instanceof User) {
            $userId = $appUser->getId();
            if (null !== $userId) {
                $analyticsUserKey = $this->analyticsUserKeyGenerator->generate($userId);
            }
        }

        $routeName = $request->attributes->get('_route');
        $routeName = \is_string($routeName) ? $routeName : null;
        $ua = $this->userAgentNormalizer->normalize($request->headers->get('User-Agent'));

        $this->recorder->record(
            occurredAt: $this->clock->now(),
            routeName: $routeName,
            featureArea: $this->featureAreaResolver->resolve($routeName),
            httpStatus: $statusCode,
            isAuthenticated: $isAuthenticated,
            userRole: $userRole,
            analyticsUserKey: $analyticsUserKey,
            visitorKey: $keys['visitorKey'],
            sessionKey: $keys['sessionKey'],
            browserFamily: $ua['browserFamily'],
            deviceType: $ua['deviceType'],
            countedAccess: $this->countedAccessClassifier->isCountedAccess(
                method: $request->getMethod(),
                httpStatus: $statusCode,
                routeName: $routeName,
                deviceType: $ua['deviceType'],
                isFrameRequest: AnalyticsRequestClassification::isFrameRequest($request),
                isBackgroundRequest: AnalyticsRequestClassification::isBackgroundRequest($request),
            ),
        );
    }

    private function resolveAnalyticsConsent(Request $request): bool
    {
        $user = $this->security->getUser();
        $consent = $this->cookieConsentService->resolveForRequest(
            $request,
            $user instanceof User ? $user : null,
        );

        return $this->cookieConsentService->hasAnalyticsConsent($consent);
    }
}
