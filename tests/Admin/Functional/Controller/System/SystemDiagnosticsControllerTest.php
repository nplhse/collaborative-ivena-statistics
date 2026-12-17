<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller\System;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class SystemDiagnosticsControllerTest extends WebTestCase
{
    use Factories;

    private const string URL = '/admin/operations/system-diagnostics';

    /** Set for these tests only, to prove that a configured integration shows no value. */
    private const string ROUTING_KEY = 'ors-key-that-must-never-be-shown-7f3a';

    protected function tearDown(): void
    {
        unset($_SERVER['OPENROUTESERVICE_API_KEY'], $_ENV['OPENROUTESERVICE_API_KEY']);
        parent::tearDown();
    }

    public function testAdministratorSeesEverySectionAndTheMenuEntry(): void
    {
        $client = $this->adminClient();
        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        foreach (['versions', 'extensions', 'php', 'database', 'directories', 'integrations', 'security'] as $section) {
            self::assertSelectorExists(\sprintf('[data-diagnostics-section="%s"]', $section));
        }
        self::assertSelectorExists('[data-health-check="database"]', 'the health checks of the dashboard');
        self::assertSelectorExists('[data-testid="diagnostics-schema"][data-controller="lazy-fragment"]', 'the schema comparison loads on its own');
        self::assertSelectorTextContains('#main-menu', 'System diagnostics');

        $report = $client->getCrawler()->filter('[data-testid="diagnostics-report"]')->text(normalizeWhitespace: false);
        self::assertStringStartsWith('System diagnostics', $report);
        self::assertStringContainsString('- Pending migrations: ', $report);
        self::assertStringContainsString('- intl: loaded [ok]', $report);
        // Test environment: key and sodium present, obligation off, sign-in lock on (config/packages/app.yaml).
        self::assertStringContainsString("Security\n- Two-factor authentication: available [ok]\n- Required for administrators: off [info]\n- Sign-in lock after wrong passwords: on [info]", $report);
    }

    public function testOtherUsersHaveNoAccess(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asBoardMember()->create());

        $client->request('GET', self::URL);
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', self::URL.'/schema');
        self::assertResponseStatusCodeSame(403);
    }

    public function testSchemaComparisonReturnsOneRatedRow(): void
    {
        $client = $this->adminClient();
        $client->request('GET', self::URL.'/schema');

        self::assertResponseIsSuccessful();
        // A bare table row: an HTML parser drops it outside a table, so the markup is checked as text.
        $row = (string) $client->getResponse()->getContent();
        self::assertSame(1, substr_count($row, '<tr>'));
        self::assertStringContainsString('Schema matches the mapping', $row);
        self::assertMatchesRegularExpression('/data-diagnostics-status="(ok|warning)"/', $row);
    }

    public function testNoSecretIsShown(): void
    {
        $_SERVER['OPENROUTESERVICE_API_KEY'] = $_ENV['OPENROUTESERVICE_API_KEY'] = self::ROUTING_KEY;
        $client = $this->adminClient();

        $client->request('GET', self::URL);
        $page = (string) $client->getResponse()->getContent();
        $client->request('GET', self::URL.'/schema');
        $page .= (string) $client->getResponse()->getContent();

        $databaseUrl = (string) ($_SERVER['DATABASE_URL'] ?? getenv('DATABASE_URL'));
        $secrets = [
            'DATABASE_URL' => $databaseUrl,
            // The local test password can be a common word ("password"), so the credentials are checked as a pair.
            'database credentials' => parse_url($databaseUrl, \PHP_URL_USER).':'.parse_url($databaseUrl, \PHP_URL_PASS),
            'APP_SECRET' => (string) ($_SERVER['APP_SECRET'] ?? ''),
            'APP_HASH_KEY' => (string) ($_SERVER['APP_HASH_KEY'] ?? ''),
            'APP_TWO_FACTOR_KEY' => (string) ($_SERVER['APP_TWO_FACTOR_KEY'] ?? ''),
            'OPENROUTESERVICE_API_KEY' => self::ROUTING_KEY,
        ];
        foreach ($secrets as $name => $secret) {
            self::assertNotSame('', $secret, $name.' is set in the test environment');
            self::assertStringNotContainsString($secret, $page, $name);
        }
        self::assertStringNotContainsString('phpinfo', $page);
        self::assertStringContainsString('Geocoding and isochrones (openrouteservice)', $page);
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        return $client;
    }
}
