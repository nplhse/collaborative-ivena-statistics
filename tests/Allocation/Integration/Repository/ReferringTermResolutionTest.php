<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Repository;

use App\Allocation\Application\FreeText\Extraction\FreeTextExtractionBackfill;
use App\Allocation\Application\FreeText\Referring\ReferringLinkReresolver;
use App\Allocation\Application\FreeText\Review\ReferringReviewService;
use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Domain\Entity\ReferringTerm;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * Referring hospital terms through the backfill and the re-resolve run with the real stores, registry, catalog query
 * and the strategies as wired by their tag priority (ADR 054, section 7), on an invented catalog.
 */
#[ResetDatabase]
final class ReferringTermResolutionTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /** @var list<int> receiving, Musterstadt, second Doppelstadt hospital */
    private array $hospitals = [];

    /**
     * Catalog: 'Klinikum Doppelstadt Nord' in Doppelstadt (receives every allocation), 'Klinikum Musterstadt' in
     * Musterstadt, 'St. Beispiel Doppelstadt' in Doppelstadt.
     * Texts in id order: 'aus KH Musterstadt'; 'von Klinikum Doppelstadt'; 'aus KH Irgendwo, aus KH Musterstadt';
     * 'aus KH Nord'.
     * Expected: 4 term rows (musterstadt, doppelstadt, irgendwo, nord). Links: 1 → Musterstadt by name; 2 → St.
     * Beispiel, the only Doppelstadt hospital besides the receiving one; 3 → irgendwo unresolved, Musterstadt by name;
     * 4 → nord is the receiving hospital itself, unresolved. Candidates: allocations 1, 2 and 3 (3 of 4).
     */
    public function testTheBackfillStoresAndResolvesTheTerms(): void
    {
        $ids = $this->fixture();

        $result = $this->backfill()->run(2);

        self::assertSame(4, $result['created_referring_terms']);
        self::assertSame(4, $result['summary']->textsWithReferringTerm);
        self::assertSame(3, $result['summary']->allocationsWithReferringCandidate);
        [$receiving, $musterstadt, $beispiel] = $this->hospitals;
        self::assertSame(
            [
                [$ids[0], 'musterstadt', $musterstadt, 'catalog_name'],
                [$ids[1], 'doppelstadt', $beispiel, 'place_without_receiving'],
                [$ids[2], 'irgendwo', null, null],
                [$ids[2], 'musterstadt', $musterstadt, 'catalog_name'],
                [$ids[3], 'nord', null, null],
            ],
            $this->links(),
        );
        self::assertNotContains($receiving, array_column($this->links(), 2));
    }

    /**
     * After the backfill of the same texts: Musterstadt is renamed to 'Klinikum Woanders' in Woanders, and the term
     * irgendwo is assigned to St. Beispiel by a review decision.
     * Expected: 5 links resolved again, 3 changed (both musterstadt links now unresolved, irgendwo → St. Beispiel by
     * decision, doppelstadt unchanged). A second run changes nothing.
     */
    public function testTheReresolveRunFollowsCatalogChangesAndDecisions(): void
    {
        $ids = $this->fixture();
        $this->backfill()->run();
        [, $musterstadt, $beispiel] = $this->hospitals;
        $this->connection()->executeStatement("UPDATE hospital SET name = 'Klinikum Woanders', address_city = 'Woanders' WHERE id = :id", ['id' => $musterstadt]);
        $this->connection()->executeStatement("UPDATE referring_term SET decision = 'hospital', hospital_id = :id WHERE term = 'irgendwo'", ['id' => $beispiel]);

        self::assertSame(['links' => 5, 'changed' => 3], $this->reresolver()->run(2));

        self::assertSame(
            [
                [$ids[0], 'musterstadt', null, null],
                [$ids[1], 'doppelstadt', $beispiel, 'place_without_receiving'],
                [$ids[2], 'irgendwo', $beispiel, 'decision'],
                [$ids[2], 'musterstadt', null, null],
                [$ids[3], 'nord', null, null],
            ],
            $this->links(),
        );
        self::assertSame(['links' => 5, 'changed' => 0], $this->reresolver()->run(2));
    }

    /**
     * Review decisions after the backfill of the same texts: irgendwo is assigned to Musterstadt, nord is marked as the
     * place Doppelstadt, musterstadt is rejected.
     * Expected: irgendwo → Musterstadt by decision; nord in allocation 4 (received by Doppelstadt Nord) → St. Beispiel,
     * the other Doppelstadt hospital, by decision; both musterstadt links deleted; doppelstadt untouched. A new
     * extraction of all texts links the rejected term no more.
     */
    public function testReviewDecisionsResolveTheirTermAndRejectedTermsStayUnlinked(): void
    {
        $ids = $this->fixture();
        $this->backfill()->run();
        [, $musterstadt, $beispiel] = $this->hospitals;
        $service = $this->reviewService();
        $em = $this->entityManager();

        $service->assignHospital($this->term('irgendwo'), $em->find(Hospital::class, $musterstadt) ?? self::fail('hospital'));
        $service->markAsPlace($this->term('nord'), 'Doppelstadt');
        $service->reject($this->term('musterstadt'));

        $expected = [
            [$ids[1], 'doppelstadt', $beispiel, 'place_without_receiving'],
            [$ids[2], 'irgendwo', $musterstadt, 'decision'],
            [$ids[3], 'nord', $beispiel, 'decision'],
        ];
        self::assertSame($expected, $this->links());

        $this->connection()->executeStatement('UPDATE allocation SET free_text_extractor_version = NULL');
        $this->backfill()->run();

        self::assertSame($expected, $this->links());
    }

    /**
     * Reopening a decided term hands it back to the strategies: irgendwo, assigned to St. Beispiel and reopened, is
     * unresolved again.
     */
    public function testReopeningATermResolvesItByTheStrategiesAgain(): void
    {
        $ids = $this->fixture();
        $this->backfill()->run();
        [, , $beispiel] = $this->hospitals;
        $term = $this->term('irgendwo');
        $this->reviewService()->assignHospital($term, $this->entityManager()->find(Hospital::class, $beispiel) ?? self::fail('hospital'));

        $this->reviewService()->reopen($term);

        self::assertContains([$ids[2], 'irgendwo', null, null], $this->links());
    }

    private function term(string $term): ReferringTerm
    {
        return $this->entityManager()->getRepository(ReferringTerm::class)->findOneBy(['term' => $term]) ?? self::fail('term '.$term);
    }

    private function reviewService(): ReferringReviewService
    {
        /** @var ReferringReviewService $service */
        $service = self::getContainer()->get(ReferringReviewService::class);

        return $service;
    }

    private function entityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }

    /**
     * @return list<int> allocation ids in order
     */
    private function fixture(): array
    {
        self::bootKernel();
        $hospitals = $this->createFreeTextBase(3);
        $this->hospitals = array_map(static fn (Hospital $hospital): int => (int) $hospital->getId(), $hospitals);
        foreach ([['Klinikum Doppelstadt Nord', 'Doppelstadt'], ['Klinikum Musterstadt', 'Musterstadt'], ['St. Beispiel Doppelstadt', 'Doppelstadt']] as $i => [$name, $city]) {
            $this->connection()->executeStatement(
                'UPDATE hospital SET name = :name, address_city = :city WHERE id = :id',
                ['name' => $name, 'city' => $city, 'id' => $this->hospitals[$i]],
            );
        }

        foreach (['aus KH Musterstadt', 'von Klinikum Doppelstadt', 'aus KH Irgendwo, aus KH Musterstadt', 'aus KH Nord'] as $notes) {
            $this->allocationWithNotes($notes);
        }

        return array_map(intval(...), $this->connection()->fetchFirstColumn('SELECT id FROM allocation ORDER BY id'));
    }

    /**
     * @return list<array{int, string, int|null, string|null}> allocation, term, resolved hospital, strategy
     */
    private function links(): array
    {
        return array_map(
            static fn (array $row): array => [
                (int) $row['allocation_id'],
                (string) $row['term'],
                null === $row['resolved_hospital_id'] ? null : (int) $row['resolved_hospital_id'],
                null === $row['resolved_by'] ? null : (string) $row['resolved_by'],
            ],
            $this->connection()->fetchAllAssociative(
                'SELECT l.allocation_id, t.term, l.resolved_hospital_id, l.resolved_by FROM allocation_referring_term l '
                .'JOIN referring_term t ON t.id = l.referring_term_id ORDER BY l.allocation_id, t.term',
            ),
        );
    }

    private function backfill(): FreeTextExtractionBackfill
    {
        /** @var FreeTextExtractionBackfill $backfill */
        $backfill = self::getContainer()->get(FreeTextExtractionBackfill::class);

        return $backfill;
    }

    private function reresolver(): ReferringLinkReresolver
    {
        /** @var ReferringLinkReresolver $reresolver */
        $reresolver = self::getContainer()->get(ReferringLinkReresolver::class);

        return $reresolver;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }
}
