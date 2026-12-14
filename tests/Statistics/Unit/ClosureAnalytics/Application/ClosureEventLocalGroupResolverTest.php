<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Unit\ClosureAnalytics\Application;

use App\Statistics\ClosureAnalytics\Application\ClosureEventLocalGroupResolver;
use App\Statistics\ClosureAnalytics\Application\Contract\ClosureGroupEventKeyReaderInterface;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureEventType;
use App\Statistics\ClosureAnalytics\Application\DTO\ClosureIntervalRow;
use PHPUnit\Framework\TestCase;

final class ClosureEventLocalGroupResolverTest extends TestCase
{
    public function testResolveBuildsLabelsFromAssignedSourceGroupsOnly(): void
    {
        // Only the assigned source groups are looked up, once.
        $reader = $this->createMock(ClosureGroupEventKeyReaderInterface::class);
        $reader->expects(self::once())
            ->method('eventKeysForSourceGroups')
            ->with(1, ['grp-a', 'grp-b'])
            ->willReturn(['grp-a' => '42']);
        $resolver = new ClosureEventLocalGroupResolver($reader);
        $members = [
            $this->member(sourceGroupId: 'grp-a', closureUnit: 'Ward A', eventKey: '99'),
            $this->member(sourceGroupId: null, closureUnit: 'Other'),
            $this->member(sourceGroupId: 'grp-b', closureUnit: 'Ward B', eventKey: '99'),
        ];

        $groups = $resolver->resolve(1, '99', $members);

        self::assertCount(2, $groups);
        self::assertSame('grp-a', $groups[0]->sourceGroupId);
        self::assertSame('Ward A', $groups[0]->label);
        self::assertSame('42', $groups[0]->eventKey);
        self::assertFalse($groups[0]->current);
        self::assertSame('grp-b', $groups[1]->sourceGroupId);
        self::assertNull($groups[1]->eventKey);
    }

    public function testResolveKeepsNumericSourceGroupIdsAsStrings(): void
    {
        // The numeric group id is passed as a string.
        $reader = $this->createMock(ClosureGroupEventKeyReaderInterface::class);
        $reader->expects(self::once())
            ->method('eventKeysForSourceGroups')
            ->with(40, ['215633'])
            ->willReturn([215633 => '861']);
        $resolver = new ClosureEventLocalGroupResolver($reader);
        $groups = $resolver->resolve(40, '861', [
            $this->member(sourceGroupId: '215633', closureUnit: 'Ward A'),
            $this->member(sourceGroupId: '215633', closureUnit: 'Ward B'),
        ]);

        self::assertCount(1, $groups);
        self::assertSame('215633', $groups[0]->sourceGroupId);
        self::assertSame('215633', $groups[0]->label, 'Two units fall back to the group id as label.');
        self::assertSame('861', $groups[0]->eventKey);
        self::assertTrue($groups[0]->current);
    }

    public function testResolveWithoutAssignedSourceGroupsReadsNothing(): void
    {
        $reader = $this->createMock(ClosureGroupEventKeyReaderInterface::class);
        $reader->expects(self::never())->method('eventKeysForSourceGroups');

        $groups = new ClosureEventLocalGroupResolver($reader)->resolve(1, '1', [$this->member(closureUnit: 'Unit')]);

        self::assertSame([], $groups);
    }

    public function testResolveMarksCurrentGroupEvent(): void
    {
        $resolver = new ClosureEventLocalGroupResolver($this->reader(['grp-a' => '7']));
        $groups = $resolver->resolve(3, '7', [$this->member(sourceGroupId: 'grp-a', closureUnit: 'Unit')]);

        self::assertTrue($groups[0]->current);
    }

    private function member(
        ?string $sourceGroupId = null,
        ?string $closureUnit = null,
        string $eventKey = '1',
    ): ClosureIntervalRow {
        return new ClosureIntervalRow(
            id: 1,
            hospitalId: 1,
            hospitalName: 'Hospital',
            specialityName: 'Spec',
            departmentName: 'Dept',
            startsAt: new \DateTimeImmutable('2026-05-01 10:00:00'),
            endsAt: new \DateTimeImmutable('2026-05-01 12:00:00'),
            careLevel: 'emergency',
            reason: 'no_bed_capacity',
            closureUnit: $closureUnit,
            sourceGroupId: $sourceGroupId,
            durationMinutes: 120,
            eventKey: $eventKey,
            eventType: ClosureEventType::Cluster,
            departmentId: 10,
        );
    }

    /**
     * @param array<string, string> $eventKeys
     */
    private function reader(array $eventKeys): ClosureGroupEventKeyReaderInterface
    {
        $reader = $this->createStub(ClosureGroupEventKeyReaderInterface::class);
        $reader->method('eventKeysForSourceGroups')->willReturn($eventKeys);

        return $reader;
    }
}
