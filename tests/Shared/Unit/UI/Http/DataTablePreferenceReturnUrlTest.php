<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\UI\Http;

use App\Shared\UI\Http\DataTablePreferenceReturnUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DataTablePreferenceReturnUrlTest extends TestCase
{
    private const string PAGE = '/details?scope=public&sortBy=duration&orderBy=asc&columns=hospital&columnOrder=hospital&limit=100&page=2&cursor=c&after=a&before=b';

    private const string UNITS = '/details?scope=public&unitsSort=name&unitsOrder=asc&unitsColumns=name&unitsColumnOrder=name&unitsLimit=100&unitsPage=2';

    #[DataProvider('returnUrls')]
    public function testTheReturnUrlLosesTheKeysThatTheActionReplaces(string $action, string $url, string $expected): void
    {
        $returnUrl = DataTablePreferenceReturnUrl::after($action, $url);

        self::assertSame($expected, $returnUrl);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function returnUrls(): iterable
    {
        yield 'save keeps the sort of the main table' => ['save', self::PAGE, '/details?scope=public&sortBy=duration&orderBy=asc'];
        yield 'save drops everything of the units table' => ['save', self::UNITS, '/details?scope=public'];
        yield 'an unknown action counts as save' => ['other', self::PAGE, '/details?scope=public&sortBy=duration&orderBy=asc'];
        yield 'reset drops everything of the main table' => ['reset', self::PAGE, '/details?scope=public'];
        yield 'reset drops everything of the units table' => ['reset', self::UNITS, '/details?scope=public'];
        yield 'reset-columns keeps sort and paging' => ['reset-columns', self::PAGE, '/details?scope=public&sortBy=duration&orderBy=asc&limit=100&page=2&cursor=c&after=a&before=b'];
        yield 'reset-columns of the units table keeps its sort and paging' => ['reset-columns', self::UNITS, '/details?scope=public&unitsSort=name&unitsOrder=asc&unitsLimit=100&unitsPage=2'];
        yield 'reset-sort keeps the columns' => ['reset-sort', self::PAGE, '/details?scope=public&columns=hospital&columnOrder=hospital'];
        yield 'reset-sort of the units table keeps its columns' => ['reset-sort', self::UNITS, '/details?scope=public&unitsColumns=name&unitsColumnOrder=name'];
    }

    public function testFiltersWithListValuesStayInTheUrl(): void
    {
        $returnUrl = DataTablePreferenceReturnUrl::after('reset', '/details?closureReasons%5B0%5D=technical_fault&columns=hospital');

        self::assertSame('/details?closureReasons%5B0%5D=technical_fault', $returnUrl);
    }

    public function testAnAbsoluteUrlKeepsSchemeHostAndPort(): void
    {
        $returnUrl = DataTablePreferenceReturnUrl::after('reset', 'https://example.test:8443/details?page=2');

        self::assertSame('https://example.test:8443/details', $returnUrl);
    }

    public function testAUrlWithoutPathGoesToTheRoot(): void
    {
        $returnUrl = DataTablePreferenceReturnUrl::after('reset', '?page=2');

        self::assertSame('/', $returnUrl);
    }

    public function testAnUnparsableUrlGoesToTheRoot(): void
    {
        $returnUrl = DataTablePreferenceReturnUrl::after('reset', 'http:///details');

        self::assertSame('/', $returnUrl);
    }
}
