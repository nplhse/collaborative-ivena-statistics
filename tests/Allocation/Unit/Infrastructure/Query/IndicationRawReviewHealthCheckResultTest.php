<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Infrastructure\Query;

use App\Allocation\Domain\Enum\IndicationRawReviewHealthCheckSeverity as Severity;
use App\Allocation\Infrastructure\Query\IndicationRawReviewHealthCheckResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IndicationRawReviewHealthCheckResultTest extends TestCase
{
    #[DataProvider('resultProvider')]
    public function testStatusLabel(Severity $severity, int $count, string $expectedLabel, bool $expectedFailing): void
    {
        $result = new IndicationRawReviewHealthCheckResult('check', 'Check', $count, $severity);

        self::assertSame($expectedLabel, $result->statusLabel());
    }

    #[DataProvider('resultProvider')]
    public function testOnlyAFailWithRowsIsFailing(Severity $severity, int $count, string $expectedLabel, bool $expectedFailing): void
    {
        $result = new IndicationRawReviewHealthCheckResult('check', 'Check', $count, $severity);

        self::assertSame($expectedFailing, $result->isFailing());
    }

    /**
     * @return array<string, array{severity: Severity, count: int, expectedLabel: string, expectedFailing: bool}>
     */
    public static function resultProvider(): array
    {
        return [
            'info with rows' => ['severity' => Severity::Info, 'count' => 7, 'expectedLabel' => 'INFO', 'expectedFailing' => false],
            'warn without rows' => ['severity' => Severity::Warn, 'count' => 0, 'expectedLabel' => 'OK', 'expectedFailing' => false],
            'warn with rows' => ['severity' => Severity::Warn, 'count' => 2, 'expectedLabel' => 'WARN', 'expectedFailing' => false],
            'fail without rows' => ['severity' => Severity::Fail, 'count' => 0, 'expectedLabel' => 'OK', 'expectedFailing' => false],
            'fail with rows' => ['severity' => Severity::Fail, 'count' => 1, 'expectedLabel' => 'FAIL', 'expectedFailing' => true],
        ];
    }
}
