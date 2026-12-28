<?php

declare(strict_types=1);

namespace App\Tests\Admin\Unit\UI\Http\Controller;

use App\Admin\UI\Http\Controller\CatalogNamePrefill;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class CatalogNamePrefillTest extends TestCase
{
    /**
     * @return iterable<string, array{?Request, ?string}>
     */
    public static function requests(): iterable
    {
        yield 'no request' => [null, null];
        yield 'no prefill' => [new Request(), null];
        yield 'only spaces' => [new Request(['prefillName' => '   ']), null];
        yield 'a name with spaces around it' => [new Request(['prefillName' => '  Geriatrie ']), 'Geriatrie'];
        yield 'a name longer than the column' => [new Request(['prefillName' => str_repeat('ä', 300)]), str_repeat('ä', 255)];
    }

    #[DataProvider('requests')]
    public function testTheNameComesFromTheQuery(?Request $request, ?string $expected): void
    {
        self::assertSame($expected, CatalogNamePrefill::fromRequest($request));
    }
}
