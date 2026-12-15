<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query\FreeText;

use App\Allocation\Infrastructure\Query\FreeText\FreeTextNotesQuery;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class FreeTextNotesQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Fixture: NULL, '', three spaces and the filled notes 'a', 'b', 'c', read with a batch size of 2.
     * Expected: 'a', 'b', 'c' in id order, across two batches; NULL and blank notes are skipped.
     */
    public function testYieldsFilledNotesInIdOrderAcrossBatches(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();
        $this->allocationWithNotes(null);
        $this->allocationWithNotes('a');
        $this->allocationWithNotes('');
        $this->allocationWithNotes('b');
        $this->allocationWithNotes('   ');
        $this->allocationWithNotes('c');

        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $query = new FreeTextNotesQuery($connection, 2);

        self::assertSame(['a', 'b', 'c'], iterator_to_array($query->filledNotes(), false));
    }
}
