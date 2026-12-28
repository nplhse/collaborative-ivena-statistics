<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI;

use App\Allocation\Domain\Enum\AllocationGender;
use App\Statistics\Application\Mapping\AllocationStatsGenderProjectionCode;
use PHPUnit\Framework\TestCase;

/**
 * PHP builds the class names from the colour key, so the stylesheet has to know every gender (#3002).
 */
final class GenderColourStylesheetTest extends TestCase
{
    public function testEveryGenderHasATokenAndItsClass(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../../../assets/styles/domain-colours.css');

        foreach (AllocationGender::cases() as $gender) {
            self::assertStringContainsString(\sprintf('--app-%s: ', $gender->colorKey()), $css);
            self::assertStringContainsString(\sprintf('.bg-%s {', $gender->colorKey()), $css);
            self::assertSame($gender->colorKey(), AllocationStatsGenderProjectionCode::tryFromDbLetter($gender->value)?->colorKey());
        }
    }
}
