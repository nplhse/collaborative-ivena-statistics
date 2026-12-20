<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Import\Domain\Entity\ImportBatchRun;
use App\Import\Domain\Entity\ImportBatchRunItem;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Default sort and filters of representative admin lists (#2547).
 */
#[ResetDatabase]
final class AdminListFilterTest extends WebTestCase
{
    use ClockSensitiveTrait;

    /**
     * Fixture: run 1 started on 1 March 2026 with items "First A" and "First B", run 2 started on 2 March 2026 with
     * item "Second". The newest run comes first, the items of one run in the order they were queued.
     */
    public function testTheBatchRunItemListShowsTheNewestRunFirst(): void
    {
        $client = $this->adminClient();
        self::mockTime('2026-03-01 10:00:00');
        $this->batchRun(['First A', 'First B']);
        self::mockTime('2026-03-02 10:00:00');
        $this->batchRun(['Second']);

        $crawler = $client->request(Request::METHOD_GET, '/admin/import-batch-run-item');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['Second', 'First A', 'First B'],
            $crawler->filter('table.datagrid tbody tr[data-id] td[data-column="importName"]')->each(static fn (Crawler $cell): string => trim($cell->text())),
        );
    }

    private function adminClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'list-filter-admin', 'locale' => 'en']));

        return $client;
    }

    /**
     * @param list<string> $importNames
     */
    private function batchRun(array $importNames): void
    {
        $run = new ImportBatchRun(['dry_run' => false]);
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $entityManager->persist($run);
        foreach ($importNames as $number => $importName) {
            $item = new ImportBatchRunItem($number + 1, $importName);
            $run->addItem($item);
            $entityManager->persist($item);
        }
        $entityManager->flush();
    }
}
