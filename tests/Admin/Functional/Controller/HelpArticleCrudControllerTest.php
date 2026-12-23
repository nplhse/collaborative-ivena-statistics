<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\HelpFeedback;
use App\Content\Domain\Entity\Page;
use App\Content\Domain\Enum\PageType;
use App\Tests\Support\Content\HelpPages;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Help articles have their own admin list (#596); the page list leaves them out.
 */
#[ResetDatabase]
final class HelpArticleCrudControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'help-admin']));
    }

    public function testTheHelpListShowsEachArticleWithItsVotes(): void
    {
        $article = HelpPages::article(HelpPages::root(), 'Rejected rows', '/help/rejected-rows', '<p>Text</p>');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([true, true, false] as $helpful) {
            $entityManager->persist(new HelpFeedback($article, UserFactory::createOne(), $helpful, 'en', new \DateTimeImmutable('2026-11-21')));
        }
        $entityManager->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/help-article');

        self::assertResponseIsSuccessful();
        self::assertSame(
            [['Rejected rows'], '👍 2 · 👎 1'],
            [
                $crawler->filter('td[data-column="articleTitle"]')->each(static fn (Crawler $cell): string => trim($cell->text())),
                trim($crawler->filter('td[data-column="helpfulVotes"]')->text()),
            ],
        );
    }

    public function testThePageListLeavesTheArticlesOutButKeepsTheHelpStartPage(): void
    {
        HelpPages::article(HelpPages::root(), 'Rejected rows', '/help/rejected-rows', '<p>Text</p>');

        $crawler = $this->client->request(Request::METHOD_GET, '/admin/page');

        self::assertResponseIsSuccessful();
        $table = $crawler->filter('table')->text();
        self::assertSame(['Help'], array_values(array_filter(['Help', 'Rejected rows'], static fn (string $title): bool => str_contains($table, $title))));
    }

    public function testNewArticlesStartBelowTheHelpStartPage(): void
    {
        $root = HelpPages::root();

        $this->submitNewArticle(['Page[helpKey]' => 'import.export', 'Page[sortOrder]' => '3']);

        self::assertResponseRedirects();
        $page = $this->storedArticle('import.export');
        self::assertSame([PageType::Help, $root->getId()], [$page->getType(), $page->getParent()?->getId()]);
    }

    #[DataProvider('invalidIcons')]
    public function testAnInvalidIconIsRejected(string $icon, string $message): void
    {
        HelpPages::root();

        $this->submitNewArticle(['Page[helpKey]' => 'import.icon', 'Page[icon]' => $icon]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="Page"]', $message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidIcons(): iterable
    {
        yield 'unknown icon' => ['tabler:does-not-exist-anywhere', 'The icon “tabler:does-not-exist-anywhere” does not exist.'];
        yield 'without icon set' => ['upload', 'Enter an icon such as tabler:file-import.'];
    }

    public function testAValidIconIsStoredTrimmed(): void
    {
        HelpPages::root();

        $this->submitNewArticle(['Page[helpKey]' => 'import.with_icon', 'Page[icon]' => ' tabler:file-import ']);

        self::assertResponseRedirects();
        self::assertSame('tabler:file-import', $this->storedArticle('import.with_icon')->getIcon());
    }

    /**
     * @param array<string, string> $values
     */
    private function submitNewArticle(array $values): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/admin/help-article/new');
        self::assertResponseIsSuccessful();
        self::assertSame(['Public', 'Signed-in users'], $crawler->filter('select[name="Page[visibility]"] option[value!=""]')->extract(['_text']));
        $form = $crawler->filter('form[name="Page"]')->form();
        // The icon is a select (#2569); the server still accepts and validates any name, as a stored icon outside the list.
        $form->disableValidation();
        $this->client->submit($form->setValues($values));
    }

    private function storedArticle(string $helpKey): Page
    {
        $page = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Page::class)->findOneBy(['helpKey' => $helpKey]);
        self::assertInstanceOf(Page::class, $page);

        return $page;
    }
}
