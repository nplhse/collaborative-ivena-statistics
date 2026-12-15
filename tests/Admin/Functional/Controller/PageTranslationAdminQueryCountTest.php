<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Content\Domain\Entity\Page;
use App\Content\Domain\Entity\PageTranslation;
use App\Content\Infrastructure\Factory\PageFactory;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The page translation admin loads the titles of the pages it shows with the pages, not with one query per page (#2565):
 * in the page select of the form and in the page column of the list.
 */
#[ResetDatabase]
final class PageTranslationAdminQueryCountTest extends WebTestCase
{
    use Factories;

    public function testThePageSelectAndTheListNeedNoQueryPerPage(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'page-query-admin']);
        $translation = $this->page(1)->translation('en');
        self::assertInstanceOf(PageTranslation::class, $translation);
        $edit = \sprintf('/admin/page-translation/%d/edit', (int) $translation->getId());
        $this->page(2);

        $formWithTwoPages = $this->queryCount($admin, $edit);
        $listWithTwoPages = $this->queryCount($admin, '/admin/page-translation');
        $this->page(3);
        $this->page(4);
        $this->page(5);
        $this->page(6);
        $formWithSixPages = $this->queryCount($admin, $edit);
        $listWithSixPages = $this->queryCount($admin, '/admin/page-translation');

        self::assertSame($formWithTwoPages, $formWithSixPages, 'The form needs as many queries with six pages as with two.');
        self::assertSame($listWithTwoPages, $listWithSixPages, 'The list needs as many queries with six pages as with two.');
    }

    public function testTheListCanBeSortedByPage(): void
    {
        $admin = UserFactory::new()->asAdmin()->create(['username' => 'page-sort-admin']);
        $this->page(2);
        $this->page(1);
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->loginUser($admin);

        $crawler = $client->request(Request::METHOD_GET, '/admin/page-translation?sort[page]=ASC');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('table.datagrid tbody tr[data-id]'), 'one row per translation');
    }

    private function page(int $number): Page
    {
        return PageFactory::createOne([
            'title' => 'Query page '.$number,
            'slug' => 'query-page-'.$number,
            'status' => PageTranslation::STATUS_DRAFT,
            'visibility' => Page::VISIBILITY_PUBLIC,
        ]);
    }

    private function queryCount(User $admin, string $url): int
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->loginUser($admin);
        $client->enableProfiler();

        $client->request(Request::METHOD_GET, $url);

        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }
}
