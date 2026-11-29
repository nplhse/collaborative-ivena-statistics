<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Integration\Http;

use App\Analytics\Application\RequestTracking\AnalyticsUserKeyGenerator;
use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Domain\Enum\BrowserFamily;
use App\Analytics\Domain\Enum\DeviceType;
use App\Analytics\Domain\Enum\FeatureArea;
use App\Analytics\Infrastructure\Http\AnalyticsCookieManager;
use App\Analytics\Infrastructure\Http\AnalyticsRequestSubscriber;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The terminate listener reuses the analytics consent resolved on kernel.response instead of
 * querying the consent table again after the EntityManager clear (#980).
 */
#[ResetDatabase]
final class AnalyticsRequestSubscriberTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    private const string SUBJECT_ID = 'analytics-subscriber-subject-0001';

    public function testTerminateReusesConsentResolvedOnResponse(): void
    {
        self::bootKernel();
        $this->storeAnalyticsConsent(true);

        $subscriber = self::getContainer()->get(AnalyticsRequestSubscriber::class);
        $request = $this->createTrackedRequest();
        $response = new Response();

        $subscriber->onKernelRequest(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onKernelResponse(new ResponseEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        // Withdraw the consent in the database between response and terminate. A second lookup
        // would see the withdrawal and record the request without keys.
        $this->storeAnalyticsConsent(false);

        $subscriber->onKernelTerminate(new TerminateEvent(self::$kernel, $request, $response));

        $recorded = $this->latestRecordedRequest();
        self::assertSame($this->visitorCookieValue($response), $recorded->getVisitorKey());
        self::assertNotNull($recorded->getSessionKey());
    }

    public function testTerminateResolvesConsentWhenResponsePhaseDidNotRun(): void
    {
        self::bootKernel();
        $this->storeAnalyticsConsent(false);

        $subscriber = self::getContainer()->get(AnalyticsRequestSubscriber::class);
        $request = $this->createTrackedRequest();

        $subscriber->onKernelRequest(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onKernelTerminate(new TerminateEvent(self::$kernel, $request, new Response()));

        $recorded = $this->latestRecordedRequest();
        self::assertNull($recorded->getVisitorKey());
        self::assertNull($recorded->getSessionKey());
    }

    public function testASignedInUserWithConsentIsRecordedWithThePseudonymousUserKeyAndRole(): void
    {
        self::bootKernel();
        $this->storeAnalyticsConsent(true);
        $user = UserFactory::new()->create(['roles' => [UserRole::USER, UserRole::PARTICIPANT]]);
        self::getContainer()->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $subscriber = self::getContainer()->get(AnalyticsRequestSubscriber::class);
        $request = $this->createTrackedRequest();
        $subscriber->onKernelRequest(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $subscriber->onKernelTerminate(new TerminateEvent(self::$kernel, $request, new Response()));

        $recorded = $this->latestRecordedRequest();
        $expectedKey = self::getContainer()->get(AnalyticsUserKeyGenerator::class)->generate((int) $user->getId());
        self::assertSame([$expectedKey, true, UserRole::PARTICIPANT], [$recorded->getAnalyticsUserKey(), $recorded->isAuthenticated(), $recorded->getUserRole()]);
    }

    public function testRecordsTimeRouteStatusAndUserAgentOfTheRequest(): void
    {
        self::bootKernel();
        self::mockTime('2026-11-19 10:00:00');
        $subscriber = self::getContainer()->get(AnalyticsRequestSubscriber::class);
        $request = $this->createTrackedRequest();
        $request->headers->set('User-Agent', 'Mozilla/5.0 (X11; Linux x86_64; rv:121.0) Gecko/20100101 Firefox/121.0');
        $subscriber->onKernelRequest(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $subscriber->onKernelTerminate(new TerminateEvent(self::$kernel, $request, new Response(status: 404)));

        $recorded = $this->latestRecordedRequest();
        self::assertSame('2026-11-19 10:00:00', $recorded->getOccurredAt()->format('Y-m-d H:i:s'));
        self::assertSame(
            [FeatureArea::Home, 404, BrowserFamily::Firefox, DeviceType::Desktop, false],
            [$recorded->getFeatureArea(), $recorded->getHttpStatus(), $recorded->getBrowserFamily(), $recorded->getDeviceType(), $recorded->isCountedAccess()],
        );
    }

    private function createTrackedRequest(): Request
    {
        $consentService = self::getContainer()->get(CookieConsentService::class);
        $request = Request::create('/');
        $request->attributes->set('_route', 'app_default');
        $request->cookies->set($consentService->subjectCookieName(), self::SUBJECT_ID);

        return $request;
    }

    private function storeAnalyticsConsent(bool $analytics): void
    {
        $consentService = self::getContainer()->get(CookieConsentService::class);
        $request = Request::create('/');
        $request->cookies->set($consentService->subjectCookieName(), self::SUBJECT_ID);

        $consent = $consentService->resolveForRequest($request, null);
        $consentService->applyPreference($consent, $analytics, null);
    }

    private function latestRecordedRequest(): AnalyticsRequest
    {
        $repository = self::getContainer()->get(AnalyticsRequestRepository::class);
        $rows = $repository->findBy(['routeName' => 'app_default'], ['id' => 'DESC'], 1);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function visitorCookieValue(Response $response): string
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if (AnalyticsCookieManager::VISITOR_COOKIE === $cookie->getName()) {
                $value = $cookie->getValue();
                self::assertIsString($value);

                return $value;
            }
        }

        self::fail('The response sets no analytics visitor cookie.');
    }
}
