<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Controller;

use App\Shared\Application\Privacy\KeyedHash;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Monitoring\Tunnel\SentryTunnel;
use App\Shared\Infrastructure\Monitoring\Tunnel\TunnelResult;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The application's endpoints for what the browser sends to Sentry (#974, docs/05-operations/observability-sentry.md).
 * Both answer 404 while Sentry is off. Their own requests are not traced and not counted by the usage analytics.
 *
 * - Envelopes of the browser SDK: signed-in users only (the SDK is only loaded in the signed-in area) whose consent
 *   covers the browser (`403` otherwise, the server does not rely on the page alone), per user rate limit.
 * - CSP violation reports: sent by the browser on any page, so public and stateless, rate-limited per IP address
 *   (keyed hash, never stored or forwarded).
 */
final class SentryTunnelController extends AbstractController
{
    /** Content types browsers use for `report-uri` reports. */
    private const array CSP_REPORT_CONTENT_TYPES = ['application/csp-report', 'application/json'];

    public function __construct(
        private readonly SentryTunnel $tunnel,
        private readonly KeyedHash $keyedHash,
        private readonly CookieConsentService $cookieConsentService,
    ) {
    }

    #[Route(SentryTunnel::TUNNEL_PATH, name: 'app_monitoring_tunnel', methods: ['POST'])]
    public function tunnel(
        Request $request,
        #[Autowire(service: 'limiter.sentry_tunnel')]
        RateLimiterFactory $sentryTunnelLimiter,
    ): Response {
        if (!$this->tunnel->isEnabled()) {
            throw $this->createNotFoundException();
        }

        $user = $this->getUser();
        if (!$user instanceof User) {
            return new Response(null, Response::HTTP_UNAUTHORIZED);
        }
        if ($this->declaresTooLargeBody($request, SentryTunnel::MAX_ENVELOPE_BYTES)) {
            return new Response(null, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }
        if (!$this->cookieConsentService->hasBrowserMonitoringConsent($this->cookieConsentService->resolveForRequest($request, $user))) {
            return new Response(null, Response::HTTP_FORBIDDEN);
        }

        $limit = $sentryTunnelLimiter->create('user_'.($user->getId() ?? 0))->consume();
        if (!$limit->isAccepted()) {
            return $this->tooManyRequests($limit->getRetryAfter());
        }

        return $this->respond($this->tunnel->forwardEnvelope($request->getContent()));
    }

    #[Route(SentryTunnel::CSP_REPORT_PATH, name: 'app_monitoring_csp_report', methods: ['POST'], stateless: true)]
    public function cspReport(
        Request $request,
        #[Autowire(service: 'limiter.sentry_csp_report')]
        RateLimiterFactory $sentryCspReportLimiter,
    ): Response {
        if (!$this->tunnel->isEnabled()) {
            throw $this->createNotFoundException();
        }

        $contentType = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
        if (!\in_array($contentType, self::CSP_REPORT_CONTENT_TYPES, true)) {
            return new Response(null, Response::HTTP_UNSUPPORTED_MEDIA_TYPE);
        }
        if ($this->declaresTooLargeBody($request, SentryTunnel::MAX_CSP_REPORT_BYTES)) {
            return new Response(null, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $limit = $sentryCspReportLimiter->create('ip_'.$this->keyedHash->ofIp($request->getClientIp()))->consume();
        if (!$limit->isAccepted()) {
            return $this->tooManyRequests($limit->getRetryAfter());
        }

        return $this->respond($this->tunnel->forwardCspReport($request->getContent()));
    }

    /**
     * Rejects a body that announces itself as too large before it is read; the tunnel checks the real length again.
     */
    private function declaresTooLargeBody(Request $request, int $maxBytes): bool
    {
        $length = $request->headers->get('Content-Length');

        return null !== $length && ctype_digit($length) && (int) $length > $maxBytes;
    }

    private function tooManyRequests(\DateTimeImmutable $retryAfter): Response
    {
        $response = new Response(null, Response::HTTP_TOO_MANY_REQUESTS);
        // HTTP date (RFC 9110): always GMT, so the time is converted first. DATE_RFC7231 is deprecated in PHP 8.5.
        $response->headers->set('Retry-After', $retryAfter->setTimezone(new \DateTimeZone('UTC'))->format('D, d M Y H:i:s \G\M\T'));

        return $response;
    }

    private function respond(TunnelResult $result): Response
    {
        $response = new Response(null, $result->statusCode, $result->headers);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
