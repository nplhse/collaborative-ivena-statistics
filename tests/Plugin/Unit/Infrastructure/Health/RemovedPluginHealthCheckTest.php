<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure\Health;

use App\Plugin\Infrastructure\Health\RemovedPluginHealthCheck;
use App\Shared\Application\Health\HealthCheckStatus;
use App\Shared\Application\Plugin\RemovedPluginsInterface;
use PHPUnit\Framework\TestCase;

final class RemovedPluginHealthCheckTest extends TestCase
{
    public function testWithoutRemovedPluginsTheCheckIsHealthy(): void
    {
        $result = new RemovedPluginHealthCheck(self::removed([]))->check();

        self::assertSame(HealthCheckStatus::Healthy, $result->status);
        self::assertSame('ok', $result->value);
        self::assertFalse($result->public);
    }

    public function testARemovedPluginMakesTheCheckDegradedAndNamesIt(): void
    {
        $result = new RemovedPluginHealthCheck(self::removed(['Cois\Plugin\Away\Migrations', 'Cois\Plugin\Gone\Migrations']))->check();

        self::assertSame(HealthCheckStatus::Degraded, $result->status);
        self::assertSame('removed, data not purged: Cois\Plugin\Away\Migrations, Cois\Plugin\Gone\Migrations', $result->value);
    }

    /**
     * @param list<string> $namespaces
     */
    private static function removed(array $namespaces): RemovedPluginsInterface
    {
        return new readonly class($namespaces) implements RemovedPluginsInterface {
            /**
             * @param list<string> $namespaces
             */
            public function __construct(private array $namespaces)
            {
            }

            #[\Override]
            public function namespaces(): array
            {
                return $this->namespaces;
            }
        };
    }
}
