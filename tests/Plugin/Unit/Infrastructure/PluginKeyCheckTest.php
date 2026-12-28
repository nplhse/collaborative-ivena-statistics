<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Contract\PluginBundleInterface;
use App\Plugin\Infrastructure\PluginKeyCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * The plugin key check when the container is built (ADR 059, "Plugin keys are permanent and unique").
 */
final class PluginKeyCheckTest extends TestCase
{
    #[DataProvider('validKeys')]
    public function testAValidKeyIsAccepted(string $key): void
    {
        self::assertSame([], PluginKeyCheck::problems([self::class => $key]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function validKeys(): iterable
    {
        yield 'letters and underscore' => ['ed_visit'];
        yield 'digits after the first letter' => ['stay2'];
        yield 'two characters' => ['ab'];
        yield '32 characters' => [str_repeat('a', 32)];
    }

    #[DataProvider('invalidKeys')]
    public function testAnInvalidKeyIsNamed(string $key): void
    {
        self::assertSame(
            [\sprintf('The plugin key "%s" of %s is invalid: it must match %s.', $key, self::class, PluginKeyCheck::PATTERN)],
            PluginKeyCheck::problems([self::class => $key]),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'one character' => ['a'];
        yield '33 characters' => [str_repeat('a', 33)];
        yield 'upper case' => ['EdVisit'];
        yield 'leading digit' => ['2stay'];
        yield 'leading underscore' => ['_visit'];
        yield 'dot, the separator of statistics keys' => ['ed.visit'];
        yield 'hyphen' => ['ed-visit'];
    }

    #[DataProvider('reservedKeys')]
    public function testAReservedKeyIsRefused(string $key): void
    {
        self::assertSame([\sprintf('The plugin key "%s" of %s is reserved.', $key, self::class)], PluginKeyCheck::problems([self::class => $key]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reservedKeys(): iterable
    {
        foreach (PluginKeyCheck::RESERVED as $key) {
            yield $key => [$key];
        }
    }

    public function testTwoBundlesWithTheSameKeyAreRefused(): void
    {
        $problems = PluginKeyCheck::problems([self::class => 'visit', \stdClass::class => 'visit', \ArrayObject::class => 'third']);

        self::assertSame([\sprintf('The plugin key "visit" is declared by more than one bundle: %s, stdClass.', self::class)], $problems);
    }

    public function testAssertValidReadsTheKeysOfPluginBundlesOnly(): void
    {
        $plugin = new class extends AbstractBundle implements PluginBundleInterface {
            public static function pluginKey(): string
            {
                return 'core';
            }

            public static function dataTables(): array
            {
                return [];
            }

            public static function displayName(): TranslatableInterface
            {
                return new TranslatableMessage('plugin');
            }
        };

        $this->expectExceptionMessageIsOrContains(\sprintf('The plugin key "core" of %s is reserved.', $plugin::class));

        PluginKeyCheck::assertValid(['Other' => \stdClass::class, 'Plugin' => $plugin::class]);
    }
}
