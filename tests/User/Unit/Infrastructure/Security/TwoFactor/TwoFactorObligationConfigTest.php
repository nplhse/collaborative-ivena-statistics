<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\Security\TwoFactor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The obligation for administrators is on by default, so production is safe without extra configuration, and off in
 * dev, demo and test (#1567, ADR 040). The test environment cannot boot prod, so it reads the configuration file.
 */
final class TwoFactorObligationConfigTest extends TestCase
{
    public function testTheObligationIsOnByDefaultAndProdUsesTheBaseValue(): void
    {
        $config = $this->config();

        self::assertTrue($this->requiredForAdmins($config['app'] ?? null), 'base value, used in prod');
        self::assertArrayNotHasKey('when@prod', $config, 'prod must use the base value');
    }

    /** @return iterable<string, array{string}> */
    public static function environmentsWithoutObligation(): iterable
    {
        yield 'dev' => ['dev'];
        yield 'demo' => ['demo'];
        yield 'test' => ['test'];
    }

    #[DataProvider('environmentsWithoutObligation')]
    public function testTheObligationIsOffIn(string $environment): void
    {
        $block = $this->config()['when@'.$environment] ?? null;

        self::assertIsArray($block, 'when@'.$environment);
        self::assertFalse($this->requiredForAdmins($block['app'] ?? null));
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        /** @var array<string, mixed> $config */
        $config = Yaml::parseFile(\dirname(__DIR__, 6).'/config/packages/app.yaml');

        return $config;
    }

    private function requiredForAdmins(mixed $app): mixed
    {
        self::assertIsArray($app);
        self::assertIsArray($app['security'] ?? null);
        self::assertIsArray($app['security']['two_factor'] ?? null);

        return $app['security']['two_factor']['required_for_admins'] ?? null;
    }
}
