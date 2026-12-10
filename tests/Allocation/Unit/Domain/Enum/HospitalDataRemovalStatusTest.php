<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Enum;

use App\Allocation\Domain\Enum\HospitalDataRemovalStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only a completed or failed removal (#1539) is final; a pending, running or waiting one goes on.
 */
final class HospitalDataRemovalStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{HospitalDataRemovalStatus, bool}>
     */
    public static function statuses(): iterable
    {
        yield 'pending' => [HospitalDataRemovalStatus::Pending, false];
        yield 'running' => [HospitalDataRemovalStatus::Running, false];
        yield 'waiting' => [HospitalDataRemovalStatus::Waiting, false];
        yield 'completed' => [HospitalDataRemovalStatus::Completed, true];
        yield 'failed' => [HospitalDataRemovalStatus::Failed, true];
    }

    #[DataProvider('statuses')]
    public function testIsFinal(HospitalDataRemovalStatus $status, bool $final): void
    {
        self::assertSame($final, $status->isFinal());
    }
}
