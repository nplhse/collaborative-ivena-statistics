<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Infrastructure\Query;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Domain\Enum\ReferringReviewSegment;
use App\Allocation\Infrastructure\Query\FreeText\ReferringReviewQuery;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Referring review reads on a small invented fixture (ADR 054, section 7).
 *
 * Hospital A 'Klinikum Musterstadt' (Musterstadt) receives 'aus KH Nordtal' twice and 'aus KH Irgendwo'; hospital B
 * 'Klinikum Nordtal' (Nordtal) receives 'aus KH Irgendwo' and 'aus KH Woanders'; 'woanders' is then rejected.
 * Scope A: nordtal (2, proposal B), irgendwo (1, none). All hospitals: nordtal (2), irgendwo (2), woanders rejected.
 */
#[ResetDatabase]
final class ReferringReviewQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /** @var array{int, int} */
    private array $hospitals;

    protected function setUp(): void
    {
        self::bootKernel();
        [$hospitalA, $hospitalB] = $this->createFreeTextBase(2);
        $this->hospitals = [(int) $hospitalA->getId(), (int) $hospitalB->getId()];
        foreach ([[0, 'Klinikum Musterstadt', 'Musterstadt'], [1, 'Klinikum Nordtal', 'Nordtal']] as [$i, $name, $city]) {
            $this->connection()->executeStatement('UPDATE hospital SET name = :name, address_city = :city WHERE id = :id', ['name' => $name, 'city' => $city, 'id' => $this->hospitals[$i]]);
        }
        foreach (['aus KH Nordtal', 'aus KH Nordtal', 'aus KH Irgendwo'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalA]);
        }
        foreach (['aus KH Irgendwo', 'aus KH Woanders'] as $notes) {
            $this->allocationWithNotes($notes, ['hospital' => $hospitalB]);
        }
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);
        $backfill->run(100);
        $this->connection()->executeStatement("UPDATE referring_term SET decision = 'rejected' WHERE term = 'woanders'");
        $this->connection()->executeStatement("DELETE FROM allocation_referring_term l USING referring_term t WHERE t.id = l.referring_term_id AND t.term = 'woanders'");
    }

    public function testTheWorklistCountsOnlyTheAllocationsInScope(): void
    {
        $rows = $this->rows(ReferringReviewSegment::Open, null, 'allocations', 'desc', [$this->hospitals[0]]);

        self::assertSame([['nordtal', 2, 1, 'Klinikum Nordtal'], ['irgendwo', 1, 0, null]], $rows);
        self::assertSame([['irgendwo', 2, 0, null], ['nordtal', 2, 1, 'Klinikum Nordtal']], $this->rows(ReferringReviewSegment::Open, null, 'term', 'asc', null));
        self::assertSame([['irgendwo', 1, 0, null]], $this->rows(ReferringReviewSegment::WithoutProposal, null, 'allocations', 'desc', [$this->hospitals[0]]));
        self::assertSame([['nordtal', 2, 1, 'Klinikum Nordtal']], $this->rows(ReferringReviewSegment::Open, 'NORD', 'allocations', 'desc', null));
        self::assertSame([['woanders', 0, 0, null]], $this->rows(ReferringReviewSegment::Rejected, null, 'allocations', 'desc', null));
        self::assertSame([], $this->rows(ReferringReviewSegment::Rejected, null, 'allocations', 'desc', [$this->hospitals[0]]));
    }

    public function testCountsAndNextOpenFollowTheScope(): void
    {
        $query = $this->query();

        self::assertSame(['open' => 2, 'without_proposal' => 1, 'decided' => 0, 'rejected' => 0], $query->counts([$this->hospitals[0]]));
        self::assertSame(['open' => 2, 'without_proposal' => 1, 'decided' => 0, 'rejected' => 1], $query->counts(null));
        self::assertSame(['open' => 0, 'without_proposal' => 0, 'decided' => 0, 'rejected' => 0], $query->counts([]));
        self::assertSame($this->termId('nordtal'), $query->nextOpen([$this->hospitals[0]], null, null));
        self::assertSame($this->termId('irgendwo'), $query->nextOpen([$this->hospitals[0]], null, $this->termId('nordtal')));
        self::assertNull($query->nextOpen([$this->hospitals[0]], null, $this->termId('irgendwo')));
    }

    public function testDetailsOfATerm(): void
    {
        $query = $this->query();
        $irgendwo = $this->termId('irgendwo');

        self::assertSame(2, $query->allocations($irgendwo, null));
        self::assertSame(1, $query->allocations($irgendwo, [$this->hospitals[1]]));
        self::assertTrue($query->hasLinksInHospitals($irgendwo, [$this->hospitals[1]]));
        self::assertFalse($query->hasLinksInHospitals($this->termId('nordtal'), [$this->hospitals[1]]));
        self::assertFalse($query->hasLinksInHospitals($irgendwo, []));
        self::assertSame(
            [['hospital_id' => $this->hospitals[1], 'hospital_name' => 'Klinikum Nordtal', 'resolved_by' => 'catalog_name', 'allocations' => 2]],
            $query->resolutions($this->termId('nordtal'), null),
        );
        self::assertSame(
            [['name' => 'Klinikum Musterstadt', 'allocations' => 1], ['name' => 'Klinikum Nordtal', 'allocations' => 1]],
            $query->receivingHospitals($irgendwo, null),
        );
        self::assertCount(1, $query->sampleAllocations($irgendwo, [$this->hospitals[0]]));
        self::assertSame(['Musterstadt', 'Nordtal'], $query->places());
    }

    /**
     * @param list<int>|null $hospitalIds
     *
     * @return list<array{string, int, int, string|null}> term, allocations, proposal hospitals, proposal name
     */
    private function rows(ReferringReviewSegment $segment, ?string $search, string $sortBy, string $orderBy, ?array $hospitalIds): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['term'], (int) $row['allocations'], (int) $row['proposal_hospitals'], null === $row['proposal_hospital_name'] ? null : (string) $row['proposal_hospital_name']],
            $this->query()->worklist($segment, $search, $sortBy, $orderBy, $hospitalIds)->executeQuery()->fetchAllAssociative(),
        );
    }

    private function termId(string $term): int
    {
        return (int) $this->connection()->fetchOne('SELECT id FROM referring_term WHERE term = :term', ['term' => $term]);
    }

    private function query(): ReferringReviewQuery
    {
        /** @var ReferringReviewQuery $query */
        $query = self::getContainer()->get(ReferringReviewQuery::class);

        return $query;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
