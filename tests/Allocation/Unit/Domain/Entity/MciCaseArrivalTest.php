<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\MciCase;
use PHPUnit\Framework\TestCase;

final class MciCaseArrivalTest extends TestCase
{
    /**
     * #1980: like an allocation, an MCI case keeps an arrival before its allocation time as recorded.
     */
    public function testArrivalBeforeCreatedAtIsKept(): void
    {
        $mciCase = new MciCase();
        $mciCase->setCreatedAt(new \DateTimeImmutable('2025-01-01 10:00:00'));

        $mciCase->setArrivalAt(new \DateTimeImmutable('2025-01-01 09:55:00'));

        self::assertSame('2025-01-01 09:55:00', $mciCase->getArrivalAt()?->format('Y-m-d H:i:s'));
    }
}
