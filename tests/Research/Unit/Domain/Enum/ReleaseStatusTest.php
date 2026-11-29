<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\ReleaseStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * How the state of a release is shown (ADR 045).
 */
#[CoversClass(ReleaseStatus::class)]
final class ReleaseStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{ReleaseStatus, string}>
     */
    public static function badges(): iterable
    {
        yield 'active' => [ReleaseStatus::Active, 'blue'];
        yield 'used' => [ReleaseStatus::Used, 'green'];
        yield 'expired' => [ReleaseStatus::Expired, 'secondary'];
        yield 'revoked' => [ReleaseStatus::Revoked, 'red'];
    }

    #[DataProvider('badges')]
    public function testEveryStatusHasABadgeColour(ReleaseStatus $status, string $badgeVariant): void
    {
        $badge = $status->badgeVariant();

        self::assertSame($badgeVariant, $badge);
    }

    public function testTheLabelKeyIsNamedAfterTheStatus(): void
    {
        $labelKey = ReleaseStatus::Used->labelKey();

        self::assertSame('data_request.release.status.used', $labelKey);
    }
}
