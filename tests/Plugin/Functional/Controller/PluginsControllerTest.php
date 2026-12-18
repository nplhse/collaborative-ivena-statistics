<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Functional\Controller;

use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Page "Plugins" under System (ADR 057), with the plugins of this repository.
 */
#[ResetDatabase]
final class PluginsControllerTest extends WebTestCase
{
    use Factories;

    private const string URL = '/admin/operations/plugins';

    public function testAdministratorSeesTheInstalledPluginAndTheMenuEntry(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-kpi-card="plugins_installed"] [data-kpi-value]', '1');
        self::assertSelectorTextSame('[data-kpi-card="plugins_api_version"] [data-kpi-value]', '1.0.0');
        self::assertSelectorNotExists('[data-kpi-card="plugins_without_plugin"]');
        self::assertSelectorTextContains('[data-plugin="nplhse/cois-ed-visit"]', 'ed_visit');
        self::assertSelectorTextContains('[data-plugin="nplhse/cois-ed-visit"]', 'compatible');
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
