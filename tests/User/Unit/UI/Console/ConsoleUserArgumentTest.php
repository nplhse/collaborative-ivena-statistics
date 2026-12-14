<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\UI\Console;

use App\User\UI\Console\ConsoleUserArgument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsoleUserArgumentTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function values(): iterable
    {
        yield 'an id' => ['7', 7];
        yield 'spaces around an id' => [' 12 ', 12];
        yield 'a username' => ['alice', null];
        yield 'zero' => ['0', null];
        yield 'negative' => ['-3', null];
        yield 'decimal' => ['1.5', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('values')]
    public function testOnlyPositiveIntegersAreIds(string $value, ?int $expected): void
    {
        self::assertSame($expected, ConsoleUserArgument::id($value));
    }
}
