<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Http;

use App\Shared\UI\Http\SafeRedirectTargetResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SafeRedirectTargetResolverTest extends TestCase
{
    private SafeRedirectTargetResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new SafeRedirectTargetResolver();
    }

    #[DataProvider('isSafeProvider')]
    public function testIsSafe(string $target, bool $expected): void
    {
        $request = Request::create('https://app.example/current');

        self::assertSame($expected, $this->resolver->isSafe($request, $target));
    }

    /**
     * @return iterable<string, array{0: string, 1: bool}>
     */
    public static function isSafeProvider(): iterable
    {
        yield 'local path' => ['/statistics/analysis/library', true];
        yield 'local path with query' => ['/explore?x=1', true];
        yield 'protocol relative' => ['//evil.example/phish', false];
        yield 'external absolute' => ['https://evil.example/phish', false];
        yield 'same host absolute' => ['https://app.example/statistics/analysis/library', true];
        yield 'same host root' => ['https://app.example', true];
        yield 'empty' => ['', false];
        yield 'backslash after slash' => ['/\\evil.example/phish', false];
        yield 'backslash inside path' => ['/statistics\\..\\evil', false];
        yield 'tab before second slash' => ["/\t/evil.example", false];
        yield 'line break' => ["/statistics\n/evil", false];
        yield 'null byte' => ["/statistics\0", false];
        yield 'delete character' => ["/\x7F/evil.example", false];
        yield 'same host absolute with backslash' => ['https://app.example/\\evil.example', false];
    }

    public function testResolveReturnsCandidateWhenSafe(): void
    {
        $request = Request::create('https://app.example/current');

        self::assertSame(
            '/statistics/analysis/library',
            $this->resolver->resolve('/statistics/analysis/library', $request, '/fallback'),
        );
    }

    #[DataProvider('unsafeCandidateProvider')]
    public function testResolveReturnsFallbackWhenUnsafeOrEmpty(?string $candidate): void
    {
        $request = Request::create('https://app.example/current');

        $target = $this->resolver->resolve($candidate, $request, '/fallback');

        self::assertSame('/fallback', $target);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function unsafeCandidateProvider(): iterable
    {
        yield 'external absolute' => ['https://evil.example/x'];
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'protocol relative' => ['//evil.example'];
    }
}
