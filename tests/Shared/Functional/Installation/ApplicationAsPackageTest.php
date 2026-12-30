<?php

declare(strict_types=1);

namespace App\Tests\Shared\Functional\Installation;

use App\Tests\Fixtures\Installation\Kernel;
use App\Tests\Fixtures\Installation\OwnBundle;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Twig\Environment;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * The application inside an installation, whose project directory is not that of the application (ADR 061, #2757).
 * A path that still starts at the project directory fails without an error, for example an overridden bundle template.
 */
#[ResetDatabase]
final class ApplicationAsPackageTest extends WebTestCase
{
    #[\Override]
    protected static function getKernelClass(): string
    {
        return Kernel::class;
    }

    public function testTheInstallationAddsItsBundlesAndOverridesTheConfiguration(): void
    {
        $container = self::getContainer();

        self::assertSame(\dirname(__DIR__, 3).'/Fixtures/Installation', $container->getParameter('kernel.project_dir'));
        self::assertSame(\dirname(__DIR__, 4), $container->getParameter('app.core_dir'));
        self::assertContains(OwnBundle::class, (array) $container->getParameter('kernel.bundles'));
        self::assertSame('Blog of the installation', $container->getParameter('app.blog.title'));
        self::assertSame('25M', $container->getParameter('app.media_max_size'));
        self::assertSame('15M', $container->getParameter('app.imports_max_size'), 'the default of the application');
    }

    public function testAPageHasItsTemplateTranslationsIconsAndScripts(): void
    {
        $crawler = self::createClient()->request(Request::METHOD_GET, '/login');

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Login');
        self::assertGreaterThan(0, $crawler->filter('svg')->count());
        self::assertStringContainsString('"app": "/assets/app-', $crawler->filter('script[type="importmap"]')->text());
    }

    public function testTheErrorPageIsThatOfTheApplication(): void
    {
        self::createClient()->request(Request::METHOD_GET, '/_error_preview/404');

        self::assertSelectorExists('[data-testid="error-navigation"]', 'templates/bundles/TwigBundle of the application');
    }

    public function testTheAdminTemplatesOfTheApplicationWinOverThoseOfEasyAdmin(): void
    {
        $template = self::getContainer()->get(Environment::class)->load('@EasyAdmin/layout.html.twig');

        self::assertSame(\dirname(__DIR__, 4).'/templates/bundles/EasyAdminBundle/layout.html.twig', $template->getSourceContext()->getPath());
    }

    public function testOwnSecurityConfigurationKeepsTheAdminAreaProtected(): void
    {
        self::createClient()->request(Request::METHOD_GET, '/admin');

        self::assertResponseRedirects('/login');
    }
}
