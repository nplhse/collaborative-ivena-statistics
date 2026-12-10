<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO\Quality;

use App\Import\Application\Analysis\DTO\ClassifiedRejectReason;
use App\Import\Application\DTO\Quality\ImportRejectReasonCounts;
use App\Import\Application\Quality\RejectReasonFilter;
use PHPUnit\Framework\TestCase;

/**
 * Reject reasons of one import as counts of rows (#1574): each row counts once per reason and once per value.
 */
final class ImportRejectReasonCountsTest extends TestCase
{
    public function testEachRowCountsOncePerReasonAndValue(): void
    {
        $counts = $this->counts();

        self::assertSame(
            [
                'reasons' => [
                    ['field' => 'department', 'reason' => 'unknown', 'rows' => 2],
                    ['field' => 'age', 'reason' => 'out of range', 'rows' => 1],
                ],
                'values' => [
                    ['field' => 'department', 'reason' => 'unknown', 'value' => 'Geriatrie', 'masked' => false, 'rows' => 1],
                    ['field' => 'department', 'reason' => 'unknown', 'value' => 'Palliativ', 'masked' => false, 'rows' => 2],
                    ['field' => 'age', 'reason' => 'out of range', 'value' => 'present', 'masked' => true, 'rows' => 1],
                ],
            ],
            $counts->toArray(),
        );
    }

    public function testStoredCountsAreReadBackUnchanged(): void
    {
        $counts = $this->counts();

        self::assertSame($counts->toArray(), ImportRejectReasonCounts::fromArray(json_decode((string) json_encode($counts->toArray()), true))->toArray());
        self::assertSame($counts->reasons(), ImportRejectReasonCounts::fromArray($counts->toArray())->reasons());
        self::assertSame(['reasons' => [], 'values' => []], ImportRejectReasonCounts::fromArray(['reasons' => 'broken'])->toArray());
    }

    public function testMatchesAReasonWithOrWithoutValue(): void
    {
        $counts = $this->counts();

        self::assertTrue($counts->matches(new RejectReasonFilter('department', 'unknown')));
        self::assertTrue($counts->matches(new RejectReasonFilter('department', 'unknown', 'Palliativ')));
        self::assertFalse($counts->matches(new RejectReasonFilter('department', 'unknown', 'Neurologie')));
        self::assertFalse($counts->matches(new RejectReasonFilter('age', 'unknown')));
    }

    /**
     * Three rows: the first names two departments, the second one department twice, the third an age.
     */
    private function counts(): ImportRejectReasonCounts
    {
        $counts = new ImportRejectReasonCounts();
        $counts->addRow([$this->department('Geriatrie'), $this->department('Palliativ')]);
        $counts->addRow([$this->department('Palliativ'), $this->department('Palliativ')]);
        $counts->addRow([new ClassifiedRejectReason('age', 'out of range', 'present', true)]);

        return $counts;
    }

    private function department(string $value): ClassifiedRejectReason
    {
        return new ClassifiedRejectReason('department', 'unknown', $value, false);
    }
}
