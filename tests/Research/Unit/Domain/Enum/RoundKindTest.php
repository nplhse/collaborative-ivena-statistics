<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\RoundKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A round after a submitted revision waits for its deadline; the others end once every eligible member voted (ADR 045).
 */
#[CoversClass(RoundKind::class)]
final class RoundKindTest extends TestCase
{
    /**
     * @return iterable<string, array{RoundKind, bool}>
     */
    public static function kinds(): iterable
    {
        yield 'initial' => [RoundKind::Initial, true];
        yield 'after revision' => [RoundKind::AfterRevision, false];
        yield 'restart' => [RoundKind::Restart, true];
    }

    #[DataProvider('kinds')]
    public function testOnlyARoundAfterARevisionWaitsForItsDeadline(RoundKind $kind, bool $expected): void
    {
        $endsEarly = $kind->endsEarlyWhenAllVoted();

        self::assertSame($expected, $endsEarly);
    }
}
