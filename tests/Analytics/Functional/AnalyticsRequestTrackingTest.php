<?php

declare(strict_types=1);

namespace App\Tests\Analytics\Functional;

use App\Analytics\Domain\Entity\AnalyticsRequest;
use App\Analytics\Infrastructure\Http\AnalyticsCookieManager;
use App\Analytics\Infrastructure\Repository\AnalyticsRequestRepository;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use App\Tests\Support\Browser\CookieConsentTestHelper;
use App\User\Domain\Factory\UserFactory;
use App\User\Domain\Security\UserRole;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * End-to-end wiring of the request tracking. Which requests are skipped or count as accesses is tested in
 * AnalyticsRequestClassificationTest and CountedAccessClassifierTest; the consent handling between response and
 * terminate in AnalyticsRequestSubscriberTest.
 */
#[ResetDatabase]
final class AnalyticsRequestTrackingTest extends WebTestCase
{
    use CookieConsentTestHelper;
    use Factories;

    public function testAnalyticsConsentSetsAnalyticsCookiesAndStoresTheirKeys(): void
    {
        $client = self::createClient();
        $this->acceptAnalyticsCookiesWithoutBanner($client);

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $visitor = $client->getCookieJar()->get(AnalyticsCookieManager::VISITOR_COOKIE)?->getValue();
        $session = $client->getCookieJar()->get(AnalyticsCookieManager::SESSION_COOKIE)?->getValue();
        self::assertNotNull($visitor);
        self::assertNotNull($session);
        $row = $this->latestRequest();
        self::assertSame([$visitor, $session, null], [$row->getVisitorKey(), $row->getSessionKey(), $row->getAnalyticsUserKey()]);
    }

    public function testAdminAreaRequestsAreNotTracked(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/admin/operations/usage-analytics/overview');

        self::assertResponseIsSuccessful();
        self::assertSame(0, self::getContainer()->get(AnalyticsRequestRepository::class)->count([]));
    }

    public function testRequestsOfASignedInAdminOutsideTheAdminAreaAreTrackedWithTheAdminRole(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        $row = $this->latestRequest();
        self::assertSame(['app_default', true, UserRole::ADMIN], [$row->getRouteName(), $row->isAuthenticated(), $row->getUserRole()]);
    }

    public function testUsageAnalyticsEntryRedirectsToTheOverview(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/admin/operations/usage-analytics');

        self::assertResponseRedirects('/admin/operations/usage-analytics/overview');
    }

    /**
     * One case per input of the counted-access decision that comes from the request or the response.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('provideCountedAccessRequests')]
    public function testRequestsAreClassifiedAsCountedAccess(string $path, array $server, bool $expected): void
    {
        $client = self::createClient();

        $client->request(Request::METHOD_GET, $path, server: $server);

        self::assertSame($expected, $this->latestRequest()->isCountedAccess());
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, string>, 2: bool}>
     */
    public static function provideCountedAccessRequests(): iterable
    {
        $browser = ['HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh) AppleWebKit/537.36 Chrome/130.0 Safari/537.36'];

        yield 'page view' => ['/', $browser, true];
        yield 'turbo frame request' => ['/', $browser + ['HTTP_TURBO_FRAME' => 'content'], false];
        yield 'browser prefetch' => ['/', $browser + ['HTTP_SEC_PURPOSE' => 'prefetch;prerender'], false];
        yield 'bot' => ['/', ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1)'], false];
        yield 'not found' => ['/this-page-does-not-exist-950', $browser, false];
    }

    /**
     * Stores the decision "all cookies" for a new subject without posting the banner (#1348).
     */
    private function acceptAnalyticsCookiesWithoutBanner(KernelBrowser $client): void
    {
        $this->acceptEssentialCookiesOnly($client);

        $container = self::getContainer();
        $subjectId = (string) $client->getCookieJar()->get($container->get(CookieConsentService::class)->subjectCookieName())?->getValue();
        $repository = $container->get(CookieConsentRepository::class);
        $consent = $repository->findOneBySubjectId($subjectId);
        self::assertNotNull($consent);
        $repository->save($consent->setConsents(true));
    }

    private function latestRequest(): AnalyticsRequest
    {
        $rows = self::getContainer()->get(AnalyticsRequestRepository::class)->findBy([], ['id' => 'DESC'], 1);
        self::assertCount(1, $rows);

        return $rows[0];
    }
}
