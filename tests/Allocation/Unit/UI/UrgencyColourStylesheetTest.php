<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI;

use App\Allocation\Domain\Enum\AllocationUrgency;
use PHPUnit\Framework\TestCase;

/**
 * PHP and Twig build the class names from the enum value, so the stylesheet has to know every urgency (#2995).
 */
final class UrgencyColourStylesheetTest extends TestCase
{
    public function testEveryUrgencyHasATokenAndItsClasses(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../../../assets/styles/domain-colours.css');

        foreach (AllocationUrgency::cases() as $urgency) {
            self::assertStringContainsString(\sprintf('--app-urgency-%d: ', $urgency->value), $css);
            self::assertStringContainsString(\sprintf('.bg-urgency-%d {', $urgency->value), $css);
            self::assertStringContainsString(\sprintf('.badge-urgency-%d {', $urgency->value), $css);
            self::assertStringContainsString(\sprintf('.badge-urgency-%d-lt {', $urgency->value), $css);
        }
    }
}
