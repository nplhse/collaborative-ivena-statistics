<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\CallSignExtractor;
use App\Allocation\Application\FreeText\Extraction\CallSignOccurrence;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * All texts are invented. Expected values are written as `code|call sign|form|prefix` per occurrence, `-` for null.
 */
final class CallSignExtractorTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('texts')]
    public function testExtractsCallSigns(string $text, array $expected): void
    {
        $actual = array_map(
            static fn (CallSignOccurrence $o): string => implode('|', [
                $o->regionCode ?? '-',
                $o->callSign,
                $o->form->value,
                $o->writtenPrefix->value ?? '-',
            ]),
            new CallSignExtractor()->extract($text),
        );

        self::assertSame($expected, $actual);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function texts(): iterable
    {
        // Separators and normalisation
        yield 'dash' => ['3-83-1', ['-|3-83-1|full|-']];
        yield 'slash with leading zero' => ['3/83/01', ['-|3-83-1|full|-']];
        yield 'spaces' => ['kommt mit 3 83 1', ['-|3-83-1|full|-']];
        yield 'mixed separators with spaces' => ['3 - 83 / 1', ['-|3-83-1|full|-']];

        // Regional codes, any case, stored in upper case
        yield 'code' => ['MTK 3-83-1', ['MTK|3-83-1|full|-']];
        yield 'code in lower case' => ['wm 3-84-2', ['WM|3-84-2|full|-']];
        yield 'code in mixed case with umlaut' => ['Gö 3-83-1', ['GÖ|3-83-1|full|-']];
        yield 'vehicle prefix before code' => ['RTW MTK 3-83-1', ['MTK|3-83-1|full|rtw']];
        yield 'code before vehicle prefix' => ['MTK RTW 3-83-1', ['MTK|3-83-1|full|rtw']];
        yield 'prefix glued to the digits' => ['ktw4-85-1', ['-|4-85-1|full|ktw']];
        yield 'NKTW prefix' => ['NKTW 4-85-1', ['-|4-85-1|full|nktw']];
        yield 'Christoph is air rescue' => ['Christoph 2-11-1', ['-|2-11-1|full|rth']];

        // Aid organisations are skipped
        yield 'organisation before code' => ['DRK MKK 3-83-1', ['MKK|3-83-1|full|-']];
        yield 'organisation without code' => ['DRK 3-83-1', ['-|3-83-1|full|-']];
        yield 'only the nearest code counts' => ['Wa FKB 3-83-1', ['FKB|3-83-1|full|-']];

        // Florian with a place name
        yield 'Florian with one place word' => ['Florian Musterstadt 3-83-1', ['-|3-83-1|full|florian']];
        yield 'Florian with two place words' => ['Florian Bad Beispielheim 3-83-1', ['-|3-83-1|full|florian']];
        yield 'long word at the start is no code' => ['Beispielheim 3-83-1', ['-|3-83-1|full|-']];
        yield 'long words without Florian stop the reading' => ['Wache Beispielheim 3-83-1', ['-|3-83-1|full|-']];

        // Short and compact forms need a code
        yield 'short form with code' => ['WM 3-83', ['WM|3-83|short|-']];
        yield 'short form with prefix and code' => ['RTW MB 3-82', ['MB|3-82|short|rtw']];
        yield 'short form without code' => ['RTW 3-82', []];
        yield 'compact form with code' => ['MB 382', ['MB|382|compact|-']];
        yield 'compact form without code' => ['Zimmer 382', []];

        // Several call signs, in order
        yield 'two call signs' => ['MTK 3-83-1 und NEF 3-82-1', ['MTK|3-83-1|full|-', '-|3-82-1|full|nef']];
        yield 'stop word is no code' => ['und 3-83-1', ['-|3-83-1|full|-']];

        // No call sign
        yield 'phone number' => ['Tel 06123 45 67 89', []];
        yield 'date with slashes' => ['12/03/80', []];
        yield 'date with dots' => ['12.03.1980', []];
        yield 'short date after a code-like word' => ['ab 12/03', []];
        yield 'measurement glued to a stop word' => ['SpO2 88/90', []];
        yield 'blood pressure' => ['RR 120/80', []];
        yield 'empty' => ['', []];
    }
}
