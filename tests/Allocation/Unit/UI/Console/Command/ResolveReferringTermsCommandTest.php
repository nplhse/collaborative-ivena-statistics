<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Console\Command;

use App\Allocation\Application\Contracts\HospitalCatalogReaderInterface;
use App\Allocation\Application\Contracts\ReferringLinkStoreInterface;
use App\Allocation\Application\FreeText\Referring\CatalogNameStrategy;
use App\Allocation\Application\FreeText\Referring\HospitalCatalog;
use App\Allocation\Application\FreeText\Referring\ReferringHospitalResolver;
use App\Allocation\Application\FreeText\Referring\ReferringLinkReresolver;
use App\Allocation\UI\Console\Command\ResolveReferringTermsCommand;
use App\Tests\Allocation\Unit\Application\FreeText\Referring\ReferringCatalogFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ResolveReferringTermsCommandTest extends TestCase
{
    /**
     * Two stored links of the hospital in Doppelstadt on the invented catalog: 'musterstadt' already resolved to the
     * Musterstadt hospital by name, 'sonnenhang' stored as unresolved.
     * Expected: 2 links resolved again, 1 changed (sonnenhang → the Sonnenhang hospital by name), written as one
     * update; the output names the counts and no term.
     */
    public function testWritesOnlyChangedLinksAndPrintsCounts(): void
    {
        $store = new class implements ReferringLinkStoreInterface {
            /** @var list<array{id: int, resolved_hospital_id: int|null, resolved_by: string|null}> */
            public array $updates = [];

            #[\Override]
            public function linkBatch(int $afterId, int $limit, ?int $termId = null): array
            {
                $base = ['decision' => null, 'decided_hospital_id' => null, 'place' => null, 'receiving_hospital_id' => ReferringCatalogFixture::DOPPELSTADT_KLINIKUM];

                return 0 === $afterId ? [
                    ['id' => 1, 'term_id' => 10, 'term' => 'musterstadt', 'resolved_hospital_id' => ReferringCatalogFixture::MUSTERSTADT, 'resolved_by' => 'catalog_name', ...$base],
                    ['id' => 2, 'term_id' => 11, 'term' => 'sonnenhang', 'resolved_hospital_id' => null, 'resolved_by' => null, ...$base],
                ] : [];
            }

            #[\Override]
            public function updateResolutions(array $resolutions): void
            {
                $this->updates = [...$this->updates, ...$resolutions];
            }

            #[\Override]
            public function deleteLinksOfTerm(int $termId): void
            {
            }
        };
        $catalog = new class implements HospitalCatalogReaderInterface {
            #[\Override]
            public function catalog(): HospitalCatalog
            {
                return ReferringCatalogFixture::catalog();
            }
        };
        $tester = new CommandTester(new ResolveReferringTermsCommand(
            new ReferringLinkReresolver($store, $catalog, new ReferringHospitalResolver([new CatalogNameStrategy()])),
        ));

        self::assertSame(Command::SUCCESS, $tester->execute([]));

        self::assertSame([['id' => 2, 'resolved_hospital_id' => ReferringCatalogFixture::SONNENHANG, 'resolved_by' => 'catalog_name']], $store->updates);
        $display = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        self::assertStringContainsString('Resolved 2 referring term links again; 1 changed.', $display);
        self::assertStringNotContainsString('sonnenhang', $display);
    }
}
