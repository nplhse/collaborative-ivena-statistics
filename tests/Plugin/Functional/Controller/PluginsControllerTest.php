<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Functional\Controller;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Page "Plugins" under System (ADR 057), without a plugin package: the application is installed
 * without plugins (ADR 061), and the test bundles belong to no package.
 */
#[ResetDatabase]
final class PluginsControllerTest extends WebTestCase
{
    private const string URL = '/admin/operations/plugins';

    public function testWithoutPluginPackagesTheAdministratorSeesAnEmptyListAndTheMenuEntry(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-kpi-card="plugins_installed"] [data-kpi-value]', '0');
        self::assertSelectorTextSame('[data-kpi-card="plugins_api_version"] [data-kpi-value]', '1.0.0');
        self::assertSelectorNotExists('[data-kpi-card="plugins_without_plugin"]');
        self::assertSelectorTextContains('[data-testid="plugins-installed"]', 'No plugin is installed.');
        self::assertSelectorTextContains('[data-testid="plugins-without-plugin"]', 'There is no data of a plugin that is not installed.');
        self::assertSelectorTextContains('#main-menu', 'Plugins');
    }

    public function testOtherUsersHaveNoAccess(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asBoardMember()->create());

        $client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
    }
}
