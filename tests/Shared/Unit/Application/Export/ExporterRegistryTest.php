<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Application\Export;

use App\Shared\Application\Export\ExporterInterface;
use App\Shared\Application\Export\ExporterRegistry;
use PHPUnit\Framework\TestCase;

final class ExporterRegistryTest extends TestCase
{
    public function testReturnsTheExporterWithTheKey(): void
    {
        $first = $this->exporter('first');
        $second = $this->exporter('second');
        $registry = new ExporterRegistry([$first, $second]);

        $exporter = $registry->get('second');

        self::assertSame($second, $exporter);
    }

    public function testRefusesAnUnknownKey(): void
    {
        $registry = new ExporterRegistry([$this->exporter('first')]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Unknown exporter key: missing');

        $registry->get('missing');
    }

    private function exporter(string $key): ExporterInterface
    {
        $exporter = $this->createStub(ExporterInterface::class);
        $exporter->method('key')->willReturn($key);

        return $exporter;
    }
}
