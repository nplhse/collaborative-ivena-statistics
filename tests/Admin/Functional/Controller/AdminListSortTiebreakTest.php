<?php

declare(strict_types=1);

namespace App\Tests\Admin\Functional\Controller;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Request;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Admin lists sorted by a timestamp use id as a second sort key (#2324, like #2312 for allocations).
 *
 * Fixture: 30 import rejects of one import, all created at 1 March 2026 12:00 (mocked clock), as an import writes
 * them. The list shows 20 per page, so page 1 holds the 20 highest ids and page 2 the 10 lowest, each in descending
 * id order; together they hold every reject exactly once.
 */
#[ResetDatabase]
final class AdminListSortTiebreakTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use Factories;

    public function testPagesOfImportRejectsWithTheSameCreationTimeHoldEveryRowOnceInIdOrder(): void
    {
        $client = self::createClient();
        $client->loginUser(UserFactory::new()->asAdmin()->create(['username' => 'tiebreak-admin']));
        self::mockTime(new \DateTimeImmutable('2026-03-01 12:00:00'));
        $import = ImportFactory::createOne(['hospital' => HospitalFactory::createOne()]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $ids = [];
        for ($line = 1; $line <= 30; ++$line) {
            $reject = new ImportReject();
            $reject->setImport($import);
            $reject->setLineNumber($line);
            $reject->setMessages(['age | out of range']);
            $reject->setRow(['line' => $line]);
            $entityManager->persist($reject);
            $entityManager->flush();
            $ids[] = (int) $reject->getId();
        }
        rsort($ids);

        $client->request(Request::METHOD_GET, '/admin/import-reject');
        self::assertResponseIsSuccessful();
        $firstPage = $this->rowIds($client);

        $client->request(Request::METHOD_GET, '/admin/import-reject?page=2');
        self::assertResponseIsSuccessful();
        $secondPage = $this->rowIds($client);

        self::assertSame(\array_slice($ids, 0, 20), $firstPage);
        self::assertSame(\array_slice($ids, 20), $secondPage);
    }

    /**
     * @return list<int>
     */
    private function rowIds(KernelBrowser $client): array
    {
        return array_map(
            static fn (string $id): int => (int) $id,
            $client->getCrawler()->filter('table.datagrid tbody tr[data-id]')->extract(['data-id']),
        );
    }
}
