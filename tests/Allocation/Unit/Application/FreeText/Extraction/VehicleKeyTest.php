<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\CallSignForm;
use App\Allocation\Application\FreeText\Extraction\CallSignOccurrence;
use App\Allocation\Application\FreeText\Extraction\VehicleKey;
use App\Allocation\Domain\Enum\VehiclePrefix;
use App\Allocation\Domain\Enum\VehicleType;
use PHPUnit\Framework\TestCase;

final class VehicleKeyTest extends TestCase
{
    public function testCodedSpellingIgnoresTheAllocationsDispatchArea(): void
    {
        $key = VehicleKey::forOccurrence(new CallSignOccurrence('MTK', '3-83-1', CallSignForm::FULL, null), 7);

        self::assertSame('MTK', $key->regionCode);
        self::assertNull($key->assumedDispatchAreaId);
        self::assertSame('code:MTK:3-83-1', $key->cacheKey());
    }

    public function testSpellingWithoutCodeAssumesTheAllocationsDispatchArea(): void
    {
        $key = VehicleKey::forOccurrence(new CallSignOccurrence(null, '3-83-1', CallSignForm::FULL, null), 7);

        self::assertSame(7, $key->assumedDispatchAreaId);
        self::assertSame('area:7:3-83-1', $key->cacheKey());
    }

    public function testProposedTypeComesFromTheMiddleGroupOnly(): void
    {
        $withPrefix = VehicleKey::forOccurrence(new CallSignOccurrence(null, '3-83-1', CallSignForm::FULL, VehiclePrefix::NEF), 7);
        $compact = VehicleKey::forOccurrence(new CallSignOccurrence('MB', '382', CallSignForm::COMPACT, VehiclePrefix::RTW), 7);

        self::assertSame(VehicleType::RTW, $withPrefix->proposedType);
        self::assertSame(VehicleType::UNKNOWN, $compact->proposedType);
    }
}
