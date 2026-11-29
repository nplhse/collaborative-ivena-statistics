<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\DTO;

use App\Allocation\Application\DTO\CatalogQualityWarning;
use App\Allocation\Domain\Enum\IndicationRawReviewHealthCheckSeverity as Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CatalogQualityWarningTest extends TestCase
{
    #[DataProvider('severityProvider')]
    public function testIsFailOnlyForTheFailSeverity(Severity $severity, bool $expected): void
    {
        $warning = new CatalogQualityWarning('check', 'catalog.quality.check.check', 1, $severity);

        self::assertSame($expected, $warning->isFail());
    }

    /**
     * @return array<string, array{severity: Severity, expected: bool}>
     */
    public static function severityProvider(): array
    {
        return [
            'fail' => ['severity' => Severity::Fail, 'expected' => true],
            'warn' => ['severity' => Severity::Warn, 'expected' => false],
            'info' => ['severity' => Severity::Info, 'expected' => false],
        ];
    }
}
