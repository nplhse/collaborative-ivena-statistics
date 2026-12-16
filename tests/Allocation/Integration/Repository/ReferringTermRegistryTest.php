<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Application\Contracts\ReferringTermRegistryInterface;
use App\Allocation\Domain\Enum\ReferringTermDecision;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * The referring term registry on the real table (ADR 054, section 7).
 */
#[ResetDatabase]
final class ReferringTermRegistryTest extends KernelTestCase
{
    use Factories;

    /**
     * 'musterstadt' is met twice in one run, then decided as a place 'Doppelstadt' and met again after a reset.
     * Expected: one row; the first run counts 1 created and returns the same open state twice; after the reset the
     * state carries the decision and the place, and nothing is created.
     */
    public function testCreatesATermOnceAndReadsItsDecision(): void
    {
        self::bootKernel();
        $registry = $this->registry();

        $registry->reset();
        $first = $registry->stateFor('musterstadt');
        self::assertSame($first, $registry->stateFor('musterstadt'));
        self::assertNull($first->decision);
        self::assertSame(1, $registry->createdCount());

        $this->connection()->executeStatement("UPDATE referring_term SET decision = 'place', place = 'Doppelstadt' WHERE term = 'musterstadt'");
        $registry->reset();
        $again = $registry->stateFor('musterstadt');

        self::assertSame($first->id, $again->id);
        self::assertSame(ReferringTermDecision::PLACE, $again->decision);
        self::assertSame('Doppelstadt', $again->place);
        self::assertNull($again->hospitalId);
        self::assertSame(0, $registry->createdCount());
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT count(*) FROM referring_term'));
    }

    private function registry(): ReferringTermRegistryInterface
    {
        /** @var ReferringTermRegistryInterface $registry */
        $registry = self::getContainer()->get(ReferringTermRegistryInterface::class);

        return $registry;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
