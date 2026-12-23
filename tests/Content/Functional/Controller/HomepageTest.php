<?php

declare(strict_types=1);

namespace App\Tests\Content\Functional\Controller;

use App\Content\Domain\Entity\PageTranslation;
use App\Content\Domain\Enum\PageKey;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Factory\UserFactory;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Who sees the editorial homepage (#433) at which address. Its rules are covered by PageValidationTest.
 */
#[ResetDatabase]
final class HomepageTest extends WebTestCase
{
    public function testGuestsSeeTheHomepageAtTheRoot(): void
    {
        $client = self::createClient();
        $this->createHomepage();

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="homepage"]', 'Welcome from the database');
        self::assertSelectorNotExists('[data-testid="page-edit-action"]');
    }

    public function testADraftHomepageIsNotShown(): void
    {
        $client = self::createClient();
        $this->createHomepage(PageTranslation::STATUS_DRAFT);

        $client->request(Request::METHOD_GET, '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="homepage"]');
    }

    public function testTheOwnPathDoesNotExistForGuests(): void
    {
        $client = self::createClient();
        $this->createHomepage();

        $client->request(Request::METHOD_GET, '/welcome');

        self::assertResponseStatusCodeSame(404);
    }

    public function testAdministratorsSeeTheDashboardAtTheRootAndTheHomepageAtItsOwnPath(): void
    {
        $client = self::createClient();
        $this->createHomepage();
        $client->loginUser(UserFactory::new()->asAdmin()->create());

        $client->request(Request::METHOD_GET, '/');
        self::assertSelectorExists('[data-testid="dashboard-metrics"]');

        $client->request(Request::METHOD_GET, '/welcome');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="homepage"]', 'Welcome from the database');
        self::assertSelectorExists('[data-testid="page-edit-action"]');
    }

    public function testTheHeroHoldsTheMainHeadingAndTheKeyFiguresKeepTheChosenOrder(): void
    {
        $client = self::createClient();
        UserFactory::createMany(2);
        $this->createHomepage(content: [
            ['type' => 'hero', 'data' => [
                'title' => 'Research together',
                'buttonLabel' => 'Sign in', 'buttonUrl' => '/login',
                'secondaryButtonLabel' => 'Register', 'secondaryButtonUrl' => '/register',
            ]],
            ['type' => 'key_figures', 'data' => ['figure1' => 'users', 'figure2' => 'hospitals']],
        ]);

        $crawler = $client->request(Request::METHOD_GET, '/');

        self::assertSame(['Research together'], $crawler->filter('[data-testid="homepage"] h1')->extract(['_text']));
        self::assertSame('/login', $crawler->filter('[data-testid="page-hero"] .btn-primary')->attr('href'));
        self::assertSame(
            ['2 Users', '0 Hospitals'],
            $crawler->filter('[data-testid="page-key-figures"] .col-6')->each(static fn (Crawler $figure): string => $figure->text()),
        );
    }

    public function testAFeaturesBlockShowsItsEntriesAndSeveralImagesAsSlider(): void
    {
        $client = self::createClient();
        $this->createHomepage(content: [['type' => 'features', 'data' => [
            'title' => 'Strengths',
            'layout' => 'list',
            'items' => [['icon' => 'tabler:compass', 'title' => 'Explore', 'text' => 'Filter <b>records</b>', 'linkUrl' => '/explore']],
            'media' => [
                ['mediaId' => 1, 'src' => '/media/a.png', 'alt' => 'Chart', 'caption' => 'Trends'],
                ['mediaId' => 2, 'src' => '/media/b.png', 'alt' => 'Table'],
            ],
        ]]]);

        $crawler = $client->request(Request::METHOD_GET, '/');

        self::assertSame('Explore', $crawler->filter('[data-testid="page-feature"] h3')->text());
        self::assertSelectorTextContains('[data-testid="page-feature"]', 'Filter <b>records</b>');
        self::assertSame(['/media/a.png', '/media/b.png'], $crawler->filter('[data-testid="page-gallery"] .carousel-item img')->extract(['src']));
    }

    /**
     * @param list<array{type: string, data: array<string, mixed>}> $content
     */
    private function createHomepage(
        string $status = PageTranslation::STATUS_PUBLISHED,
        array $content = [['type' => 'richtext', 'data' => ['html' => '<p>Welcome from the database</p>']]],
    ): void {
        PageFactory::createOne([
            'title' => 'Welcome',
            'slug' => 'welcome',
            'key' => PageKey::Home,
            'status' => $status,
            'content' => $content,
        ]);
    }
}
