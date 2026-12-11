<?php

declare(strict_types=1);

namespace App\Tests\Shared\Integration\Consent;

use App\Shared\Domain\Entity\CookieConsent;
use App\Shared\Infrastructure\Consent\CookieConsentService;
use App\Shared\Infrastructure\Monitoring\Sentry\SentryMonitoringSettings;
use App\Shared\Infrastructure\Repository\CookieConsentRepository;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class CookieConsentServiceTest extends KernelTestCase
{
    use Factories;

    public function testResolveDoesNotPersistAnonymousSubjectUntilApply(): void
    {
        self::bootKernel();

        $service = self::getContainer()->get(CookieConsentService::class);
        $repository = self::getContainer()->get(CookieConsentRepository::class);

        $request = Request::create('/');

        $consent = $service->resolveForRequest($request, null);

        self::assertNull($consent->getId());
        self::assertNull($repository->findOneBySubjectId($consent->getSubjectId()));
    }

    public function testResolveReusesSubjectCookieWhenPresentWithoutDatabaseRow(): void
    {
        self::bootKernel();

        $service = self::getContainer()->get(CookieConsentService::class);

        $request = Request::create('/');
        $request->cookies->set(CookieConsentService::SUBJECT_COOKIE_NAME, 'fixed-subject-id-1234567890123456');

        $consent = $service->resolveForRequest($request, null);

        self::assertSame('fixed-subject-id-1234567890123456', $consent->getSubjectId());
        self::assertNull($consent->getId());
    }

    public function testApplyPreferenceAfterResolveAssociatesLoggedInUser(): void
    {
        self::bootKernel();

        $userProxy = UserFactory::createOne([
            'username' => 'consent-user',
        ]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $user = $entityManager->find(User::class, $userProxy->getId());
        self::assertInstanceOf(User::class, $user);

        $service = self::getContainer()->get(CookieConsentService::class);
        $repository = self::getContainer()->get(CookieConsentRepository::class);

        $request = Request::create('/');

        $consent = $service->resolveForRequest($request, $user);
        $service->applyPreference($consent, false, $user);

        $reloaded = $repository->findOneBySubjectId($consent->getSubjectId());
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getUser());
        self::assertSame($user->getId(), $reloaded->getUser()->getId());
    }

    public function testApplyPreferencePersistsAnalyticsFlag(): void
    {
        self::bootKernel();

        $service = self::getContainer()->get(CookieConsentService::class);
        $repository = self::getContainer()->get(CookieConsentRepository::class);

        $request = Request::create('/');
        $consent = $service->resolveForRequest($request, null);

        $service->applyPreference($consent, true, null);

        $reloaded = $repository->findOneBySubjectId($consent->getSubjectId());
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->getPreferences()['analytics']);
        self::assertTrue($service->hasAnalyticsConsent($reloaded));
        self::assertInstanceOf(\DateTimeImmutable::class, $reloaded->getDecidedAt());
    }

    public function testApplyPreferenceCanDeclineAnalytics(): void
    {
        self::bootKernel();

        $service = self::getContainer()->get(CookieConsentService::class);
        $repository = self::getContainer()->get(CookieConsentRepository::class);

        $request = Request::create('/');
        $consent = $service->resolveForRequest($request, null);

        $service->applyPreference($consent, false, null);

        $reloaded = $repository->findOneBySubjectId($consent->getSubjectId());
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->getPreferences()['analytics']);
        self::assertFalse($service->hasAnalyticsConsent($reloaded));
    }

    public function testPerformanceIsNotStoredWithoutSentry(): void
    {
        $service = $this->serviceWithSentryDsn(null);
        $consent = $this->decidedWithPerformance($service);

        $hasConsent = $service->hasPerformanceConsent($consent);

        self::assertFalse($hasConsent, 'The option was never shown.');
    }

    public function testPerformanceIsStoredWhileSentryIsUsed(): void
    {
        $service = $this->serviceWithSentryDsn('https://key@o1.ingest.de.sentry.io/2');
        $consent = $this->decidedWithPerformance($service);

        $hasConsent = $service->hasPerformanceConsent($consent);

        self::assertTrue($hasConsent);
    }

    public function testDescribeShowsNoMonitoringWithoutSentry(): void
    {
        $service = $this->serviceWithSentryDsn(null);
        $consent = $this->decidedWithPerformance($service);

        $description = $service->describe($consent);

        self::assertSame(['enabled' => false, 'location' => null], $description['monitoring']);
    }

    public function testDescribeShowsTheMonitoringLocationWhileSentryIsUsed(): void
    {
        $service = $this->serviceWithSentryDsn('https://key@o1.ingest.de.sentry.io/2');
        $consent = $this->decidedWithPerformance($service);

        $description = $service->describe($consent);

        self::assertSame(['enabled' => true, 'location' => 'eu'], $description['monitoring']);
    }

    public function testAPerformanceConsentUnderTheCurrentTextsCoversTheBrowser(): void
    {
        $service = $this->serviceWithSentryDsn('https://key@o1.ingest.de.sentry.io/2');
        $consent = $this->decidedWithPerformance($service);

        $description = $service->describe($consent);

        self::assertTrue($service->hasBrowserMonitoringConsent($consent));
        self::assertTrue($description['decided']);
        self::assertFalse($description['renewal']);
        self::assertTrue($description['browserMonitoring']);
    }

    /**
     * case => [Sentry DSN, analytics, performance, version, asked again, browser measured, backend traces with user id].
     *
     * @return iterable<string, array{?string, bool, bool, string, bool, bool, bool}>
     */
    public static function olderDecisions(): iterable
    {
        $dsn = 'https://key@o1.ingest.de.sentry.io/2';

        yield 'v2 with performance' => [$dsn, true, true, 'v2', true, false, true];
        yield 'v1 with performance' => [$dsn, true, true, 'v1', true, false, true];
        yield 'v2 analytics only' => [$dsn, true, false, 'v2', false, false, false];
        yield 'v2 essential only' => [$dsn, false, false, 'v2', false, false, false];
        yield 'v2 with performance, Sentry off' => [null, true, true, 'v2', false, false, true];
    }

    #[DataProvider('olderDecisions')]
    public function testOnlyAnOlderPerformanceConsentIsAskedAgain(
        ?string $dsn,
        bool $analytics,
        bool $performance,
        string $version,
        bool $askedAgain,
        bool $browserMeasured,
        bool $backendTracesWithUser,
    ): void {
        $service = $this->serviceWithSentryDsn($dsn);
        $consent = $service->resolveForRequest(Request::create('/'), null);
        $consent->setConsents($analytics, $performance);
        new \ReflectionProperty(CookieConsent::class, 'consentVersion')->setValue($consent, $version);

        $description = $service->describe($consent);

        self::assertSame($askedAgain, $service->needsRenewal($consent));
        self::assertSame($askedAgain, $description['renewal']);
        self::assertSame(!$askedAgain, $description['decided'], 'the banner shows while the decision needs renewal');
        self::assertSame($browserMeasured, $service->hasBrowserMonitoringConsent($consent));
        self::assertSame($backendTracesWithUser, $service->hasPerformanceConsent($consent), 'the older consent keeps covering the server until the new decision');
    }

    public function testANewDecisionEndsTheRenewal(): void
    {
        $service = $this->serviceWithSentryDsn('https://key@o1.ingest.de.sentry.io/2');
        $consent = $this->decidedWithPerformance($service);
        new \ReflectionProperty(CookieConsent::class, 'consentVersion')->setValue($consent, 'v2');

        $service->applyPreference($consent, false, null);

        self::assertFalse($service->needsRenewal($consent));
        self::assertSame(CookieConsent::CURRENT_VERSION, $consent->getConsentVersion());
        self::assertFalse($service->hasBrowserMonitoringConsent($consent));
    }

    public function testAttachUserLinksExistingDecidedConsentWithoutChangingPreferences(): void
    {
        self::bootKernel();

        $service = self::getContainer()->get(CookieConsentService::class);
        $repository = self::getContainer()->get(CookieConsentRepository::class);

        $firstUser = UserFactory::createOne([
            'username' => 'consent-old',
        ]);
        $secondUser = UserFactory::createOne([
            'username' => 'consent-new',
        ]);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $oldUser = $entityManager->find(User::class, $firstUser->getId());
        $newUser = $entityManager->find(User::class, $secondUser->getId());
        self::assertInstanceOf(User::class, $oldUser);
        self::assertInstanceOf(User::class, $newUser);

        $request = Request::create('/');
        $consent = $service->resolveForRequest($request, $oldUser);
        $service->applyPreference($consent, true, $oldUser);

        $service->attachUser($consent, $newUser);

        $reloaded = $repository->findOneBySubjectId($consent->getSubjectId());
        self::assertNotNull($reloaded);
        self::assertNotNull($reloaded->getUser());
        self::assertSame($newUser->getId(), $reloaded->getUser()->getId());
        self::assertTrue($reloaded->getPreferences()['analytics']);
    }

    private function serviceWithSentryDsn(?string $dsn): CookieConsentService
    {
        self::bootKernel();

        return new CookieConsentService(
            self::getContainer()->get(CookieConsentRepository::class),
            self::getContainer()->get(ClockInterface::class),
            '',
            new SentryMonitoringSettings($dsn),
        );
    }

    private function decidedWithPerformance(CookieConsentService $service): CookieConsent
    {
        $consent = $service->resolveForRequest(Request::create('/'), null);
        $service->applyPreference($consent, true, null, performance: true);

        return $consent;
    }
}
