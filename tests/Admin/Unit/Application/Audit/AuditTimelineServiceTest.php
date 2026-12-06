<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\Application\Audit;

use App\Admin\Application\Audit\AuditActivityGroup;
use App\Admin\Application\Audit\AuditActivityGrouper;
use App\Admin\Application\Audit\AuditRequestStack;
use App\Admin\Application\Audit\AuditTimelineAssembler;
use App\Admin\Application\Audit\AuditTimelineCursor;
use App\Admin\Application\Audit\AuditTimelineEntry;
use App\Admin\Application\Audit\AuditTimelineFilter;
use App\Admin\Application\Audit\AuditTimelineService;
use PHPUnit\Framework\TestCase;

/**
 * Pages of the audit timeline and the view of one request (ADR 025) over an in-memory audit log.
 * Stacking and grouping are tested in AuditTimelineAssemblerTest and AuditActivityGrouperTest, the SQL in
 * AuditTimelineQueryTest, the pages in AuditTimelineControllerTest.
 *
 * Fixture (2026-11-13, newest first):
 *
 * | id | time     | request | actor | origin    |
 * |----|----------|---------|-------|-----------|
 * | 4  | 10:00:00 | r2      | 2     | cli       |
 * | 3  | 09:00:01 | r1      | 1     | messenger |
 * | 2  | 09:00:00 | r1      | 1     | http      |
 * | 1  | 08:00:00 | r0      | 1     | http      |
 */
final class AuditTimelineServiceTest extends TestCase
{
    private InMemoryAuditTimelineReader $reader;

    protected function setUp(): void
    {
        $this->reader = new InMemoryAuditTimelineReader([
            AuditTimelineFixture::entry(1, '08:00:00', 'r0', actorId: 1),
            AuditTimelineFixture::entry(2, '09:00:00', 'r1', actorId: 1),
            AuditTimelineFixture::entry(3, '09:00:01', 'r1', actorId: 1, origin: 'messenger'),
            AuditTimelineFixture::entry(4, '10:00:00', 'r2', actorId: 2, origin: 'cli'),
        ]);
    }

    public function testAPageStacksTheEntriesOfOneRequest(): void
    {
        $page = $this->service()->page(new AuditTimelineFilter(), null);

        self::assertSame(['entry:4', 'stack:r1', 'entry:1'], $this->describe($page->items));
    }

    public function testAFullPageContinuesAfterItsOldestEntry(): void
    {
        $page = $this->service()->page(new AuditTimelineFilter(), null, 2);

        self::assertEquals(new AuditTimelineCursor(new \DateTimeImmutable('2026-11-13 09:00:01'), 3), $page->next);
    }

    public function testTheLastPageHasNoNextPage(): void
    {
        $after = new AuditTimelineCursor(new \DateTimeImmutable('2026-11-13 09:00:01'), 3);

        $page = $this->service()->page(new AuditTimelineFilter(), $after, 2);

        self::assertSame(['stack:r1', 'entry:1'], $this->describe($page->items), 'r1 is stacked with its entry on the page before');
        self::assertNull($page->next);
    }

    public function testAnEmptyPageHasNoItemsAndNoNextPage(): void
    {
        $page = $this->service()->page(new AuditTimelineFilter(actorId: 99), null);

        self::assertSame([[], null, null], [$page->items, $page->next, $page->groups]);
    }

    public function testTheActivityOfOnePersonIsGrouped(): void
    {
        $page = $this->service()->page(new AuditTimelineFilter(actorId: 1), null);

        self::assertSame(
            [AuditActivityGroup::INFERRED, AuditActivityGroup::INFERRED],
            array_map(static fn (AuditActivityGroup $group): string => $group->kind, $page->groups ?? []),
            'request r1 at 09:00 and entry 1 at 08:00 are more than 30 minutes apart',
        );
    }

    public function testTheTimelineOfEveryoneIsNotGrouped(): void
    {
        $page = $this->service()->page(new AuditTimelineFilter(), null);

        self::assertNull($page->groups);
    }

    public function testWithoutFilterEveryEntryOfARequestMatches(): void
    {
        $request = $this->service()->request('r1', new AuditTimelineFilter());

        self::assertSame([2, 3], $this->ids($request['entries']));
        self::assertNull($request['matchingIds']);
    }

    public function testWithAFilterOnlyTheMatchingEntriesOfARequestAreMarked(): void
    {
        $request = $this->service()->request('r1', new AuditTimelineFilter(origin: 'http'));

        self::assertSame([2, 3], $this->ids($request['entries']), 'the other entries stay as context');
        self::assertSame([2 => true], $request['matchingIds']);
        self::assertSame([2, 1], [$request['stats']?->total, $request['stats']?->matching]);
    }

    public function testNewEntriesAreCountedOneBeyondTheLimitToKnowThatThereAreMore(): void
    {
        $this->service()->countNewer(new AuditTimelineFilter(), new AuditTimelineCursor(new \DateTimeImmutable('2026-11-13 10:00:00'), 4));

        self::assertSame(AuditTimelineService::NEW_ENTRIES_LIMIT + 1, $this->reader->countLimit);
    }

    private function service(): AuditTimelineService
    {
        return new AuditTimelineService($this->reader, new AuditTimelineAssembler(), new AuditActivityGrouper());
    }

    /**
     * @param list<AuditTimelineEntry|AuditRequestStack> $items
     *
     * @return list<string>
     */
    private function describe(array $items): array
    {
        return array_map(
            static fn (AuditTimelineEntry|AuditRequestStack $item): string => $item instanceof AuditRequestStack ? 'stack:'.$item->requestId : 'entry:'.$item->id,
            $items,
        );
    }

    /**
     * @param list<AuditTimelineEntry> $entries
     *
     * @return list<int>
     */
    private function ids(array $entries): array
    {
        return array_map(static fn (AuditTimelineEntry $e): int => $e->id, $entries);
    }
}
