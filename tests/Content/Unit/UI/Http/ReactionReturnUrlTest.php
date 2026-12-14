<?php

declare(strict_types=1);

namespace App\Tests\Content\Unit\UI\Http;

use App\Content\UI\Http\ReactionReturnUrl;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where a reaction form without JavaScript returns to (#1844). The redirect itself is checked over HTTP in
 * `ReactionControllerTest::testWithoutJavaScriptTheFormRedirectsBack` and `::testForeignRefererFallsBackToTheHomepage`.
 */
#[CoversClass(ReactionReturnUrl::class)]
final class ReactionReturnUrlTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string}> */
    public static function referers(): iterable
    {
        // referer, expected return URL (null: the homepage); the site is http://localhost
        yield 'page of this site' => ['http://localhost/blog/plain-form?page=2#comments', 'http://localhost/blog/plain-form?page=2#comments'];
        yield 'homepage of this site' => ['http://localhost/', 'http://localhost/'];
        yield 'no referer' => [null, null];
        yield 'empty referer' => ['', null];
        yield 'foreign site' => ['https://evil.example/', null];
        yield 'host that only starts like this one' => ['http://localhost.evil.example/', null];
        yield 'host with credentials' => ['http://localhost@evil.example/', null];
        yield 'other scheme' => ['https://localhost/blog/plain-form', null];
        yield 'other port' => ['http://localhost:8080/blog/plain-form', null];
        yield 'relative path' => ['/blog/plain-form', null];
    }

    #[DataProvider('referers')]
    public function testOnlyARefererOfThisSiteIsUsed(?string $referer, ?string $expected): void
    {
        $returnUrl = ReactionReturnUrl::fromReferer($referer, 'http://localhost');

        self::assertSame($expected, $returnUrl);
    }
}
