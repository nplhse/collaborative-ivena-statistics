<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Maintenance;

use App\Shared\Infrastructure\Maintenance\MaintenanceMode;
use App\Shared\Infrastructure\Maintenance\MaintenanceModeListener;
use App\Tests\Support\Browser\ImpersonationTestHelper;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Maintenance mode (#1680, ADR 046): while the flag is on, only administrators get past the maintenance page.
 * Wiring only (listener order after the firewall, real route names, the impersonation firewall, the banner). Who
 * passes, which routes stay reachable and the empty 503 for background requests: `MaintenanceModeListenerTest`.
 */
#[ResetDatabase]
final class MaintenanceModeTest extends WebTestCase
{
    use Factories;
    use ImpersonationTestHelper;

    private KernelBrowser $client;

    private MaintenanceMode $maintenanceMode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $maintenanceMode = self::getContainer()->get(MaintenanceMode::class);
        self::assertInstanceOf(MaintenanceMode::class, $maintenanceMode);
        $this->maintenanceMode = $maintenanceMode;
        $this->maintenanceMode->disable();
    }

    protected function tearDown(): void
    {
        $this->maintenanceMode->disable();
        parent::tearDown();
    }

    public function testWithoutTheFlagNothingChanges(): void
    {
        $this->client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="maintenance-page"]');
        self::assertSelectorNotExists('[data-testid="maintenance-banner"]');
    }

    public function testVisitorsGetTheMaintenancePage(): void
    {
        $this->maintenanceMode->enable();

        $this->client->request(Request::METHOD_GET, '/', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('[data-testid="maintenance-page"]', 'Maintenance in progress');
    }

    public function testSignedInParticipantsGetTheMaintenancePage(): void
    {
        $this->maintenanceMode->enable();
        $this->client->loginUser(UserFactory::new()->asParticipant()->create());

        $this->client->request(Request::METHOD_GET, '/settings/account');

        self::assertResponseStatusCodeSame(503);
        self::assertSelectorExists('[data-testid="maintenance-page"]');
    }

    public function testTheSignInStaysReachable(): void
    {
        $this->maintenanceMode->enable();

        $this->client->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
    }

    public function testAdministratorsUseTheApplicationAndSeeTheBanner(): void
    {
        $this->maintenanceMode->enable();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/settings/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="maintenance-banner"]');
    }

    public function testTheAdminShowsTheMaintenanceAsHealthCheckInsteadOfTheBanner(): void
    {
        $this->maintenanceMode->enable();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="maintenance-banner"]');
        self::assertSelectorExists('[data-health-check="maintenance"]');
    }

    public function testAdministratorsKeepAccessWhileImpersonatingAParticipant(): void
    {
        $participant = UserFactory::new()->asParticipant()->create();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());
        $this->impersonate($this->client, $participant->getUserIdentifier());
        $this->maintenanceMode->enable();

        $this->client->request(Request::METHOD_GET, '/settings/account');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="maintenance-banner"]');
    }

    public function testInTheReadOnlyModeAdministratorsReadButCannotChangeAnything(): void
    {
        $this->maintenanceMode->enableReadOnly();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/settings/account', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="maintenance-banner"]', 'Read-only mode since');

        $this->client->request(Request::METHOD_POST, '/settings/account', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('[data-testid="read-only-page"]', 'Changes are not possible right now');
    }

    public function testTheAdminShowsTheReadOnlyModeInItsHealthCheck(): void
    {
        $this->maintenanceMode->enableReadOnly();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create());

        $this->client->request(Request::METHOD_GET, '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-health-check="maintenance"]', 'read-only');
    }

    /** A route that was removed must not stay behind in the allow list (#2444). */
    public function testEveryAllowedRouteExists(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        $routes = $router->getRouteCollection();
        $allowedRoutes = new \ReflectionClassConstant(MaintenanceModeListener::class, 'ALLOWED_ROUTES')->getValue();
        self::assertIsArray($allowedRoutes);
        self::assertNotEmpty($allowedRoutes);

        foreach ($allowedRoutes as $route) {
            self::assertIsString($route);
            self::assertNotNull($routes->get($route), \sprintf('The maintenance allow list names the unknown route "%s".', $route));
        }
    }

    /** A stateless route must not touch the session, also for a visitor who has one (#2452). */
    public function testStatelessRoutesAreBlockedWithoutReadingTheSession(): void
    {
        $this->client->loginUser(UserFactory::new()->asParticipant()->create());
        $this->client->request(Request::METHOD_GET, '/settings/account');
        $this->maintenanceMode->enable();

        $this->client->request(Request::METHOD_POST, '/monitoring/csp-report', server: ['CONTENT_TYPE' => 'application/csp-report'], content: '{}');

        self::assertResponseStatusCodeSame(503);
        self::assertSame('', (string) $this->client->getResponse()->getContent());
    }
}
