<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\VoteChoice;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only a veto needs a reason (ADR 045).
 */
#[CoversClass(VoteChoice::class)]
final class VoteChoiceTest extends TestCase
{
    /**
     * @return iterable<string, array{VoteChoice, bool}>
     */
    public static function choices(): iterable
    {
        yield 'approve' => [VoteChoice::Approve, false];
        yield 'revision' => [VoteChoice::Revision, false];
        yield 'reject' => [VoteChoice::Reject, false];
        yield 'veto' => [VoteChoice::Veto, true];
    }

    #[DataProvider('choices')]
    public function testOnlyAVetoRequiresAReason(VoteChoice $choice, bool $expected): void
    {
        $requiresReason = $choice->requiresReason();

        self::assertSame($expected, $requiresReason);
    }
}
