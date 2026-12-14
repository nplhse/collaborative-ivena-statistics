<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Statistics\Domain\Entity\SavedExplorerView;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class SavedExplorerViewCrudControllerTest extends WebTestCase
{
    use Factories;

    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'explorer-admin']));
    }

    public function testExplorerViewIndexOmitsTimestampColumns(): void
    {
        $this->view('Index Explorer View', ['metric' => 'count']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/saved-explorer-view');

        self::assertResponseIsSuccessful();
        $headers = $crawler->filter('table thead th')->each(static fn (Crawler $node): string => trim($node->text()));
        self::assertSame(
            ['Slug', 'Title', 'Category'],
            array_values(array_intersect(['Slug', 'Title', 'Category', 'Created', 'Updated'], $headers)),
        );
    }

    public function testExplorerViewDetailShowsConfigAndTimestamps(): void
    {
        $view = $this->view('Detail Explorer View', ['metric' => 'count']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/saved-explorer-view/'.$view->getId());

        self::assertResponseIsSuccessful();
        $body = $crawler->text();
        self::assertStringContainsString('Detail Explorer View', $body);
        self::assertStringContainsString('Config JSON', $body);
        self::assertStringContainsString('metric', $body);
        self::assertStringContainsString('Created', $body);
        self::assertStringContainsString('Updated', $body);
    }

    public function testExplorerViewDetailShowsTheTitleInTheConfigAsText(): void
    {
        $view = $this->view('Plain title', ['metric' => 'count', 'title' => '<b id="injected">fett</b>']);

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/saved-explorer-view/'.$view->getId());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#injected'));
        self::assertStringContainsString('<b id=\"injected\">fett<\/b>', $crawler->text());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function view(string $title, array $config): SavedExplorerView
    {
        $view = new SavedExplorerView('explorer-view', $title, 'allocations', $config, 'A description', false);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($view);
        $entityManager->flush();

        return $view;
    }
}
