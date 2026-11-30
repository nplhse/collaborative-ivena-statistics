<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Service;

use App\Import\Application\Service\ImportHospitalOverride;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImportHospitalOverrideTest extends TestCase
{
    #[DataProvider('availableEnvironments')]
    public function testIsAvailableInDevelopmentAndDemo(string $environment): void
    {
        $available = new ImportHospitalOverride($environment)->isAvailable();

        self::assertTrue($available);
    }

    #[DataProvider('otherEnvironments')]
    public function testIsUnavailableElsewhere(string $environment): void
    {
        $available = new ImportHospitalOverride($environment)->isAvailable();

        self::assertFalse($available);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function availableEnvironments(): iterable
    {
        yield 'dev' => ['dev'];
        yield 'demo' => ['demo'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherEnvironments(): iterable
    {
        yield 'test' => ['test'];
        yield 'prod' => ['prod'];
        yield 'empty' => [''];
    }
}
