<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Enum;

use App\Research\Domain\Enum\Visibility;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The reach of a timeline entry: a reply may not reach more readers than the entry it answers (ADR 045).
 */
#[CoversClass(Visibility::class)]
final class VisibilityTest extends TestCase
{
    /**
     * @return iterable<string, array{Visibility, int}>
     */
    public static function reaches(): iterable
    {
        yield 'internal' => [Visibility::Internal, 0];
        yield 'private' => [Visibility::Private, 1];
        yield 'public' => [Visibility::Public, 2];
    }

    /**
     * @return iterable<string, array{Visibility, Visibility, bool}>
     */
    public static function comparisons(): iterable
    {
        yield 'internal is narrower than private' => [Visibility::Internal, Visibility::Private, true];
        yield 'internal is narrower than public' => [Visibility::Internal, Visibility::Public, true];
        yield 'private is narrower than public' => [Visibility::Private, Visibility::Public, true];
        yield 'private is not narrower than itself' => [Visibility::Private, Visibility::Private, false];
        yield 'public is not narrower than private' => [Visibility::Public, Visibility::Private, false];
        yield 'private is not narrower than internal' => [Visibility::Private, Visibility::Internal, false];
    }

    #[DataProvider('reaches')]
    public function testTheLevelsReachMoreReadersFromInternalToPublic(Visibility $visibility, int $expected): void
    {
        $reach = $visibility->reach();

        self::assertSame($expected, $reach);
    }

    #[DataProvider('comparisons')]
    public function testALevelIsNarrowerWhenItReachesFewerReaders(Visibility $visibility, Visibility $other, bool $expected): void
    {
        $narrower = $visibility->isNarrowerThan($other);

        self::assertSame($expected, $narrower);
    }
}
