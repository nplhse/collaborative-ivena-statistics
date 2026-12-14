<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Import\Application\Mapping\DispatchAreaNameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DispatchAreaNameNormalizerTest extends TestCase
{
    private DispatchAreaNameNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new DispatchAreaNameNormalizer();
    }

    #[DataProvider('dispatchAreaProvider')]
    public function testNormalize(?string $input, ?string $expected): void
    {
        self::assertSame($expected, $this->normalizer->normalize($input));
    }

    /**
     * @return iterable<string, array{0: string|null, 1: string|null}>
     */
    public static function dispatchAreaProvider(): iterable
    {
        yield 'issue 126 Groá-Gerau typo' => ['Groá-Gerau', 'Groß-Gerau'];
        yield 'issue 122 trailing Kreis without dash' => ['Rheingau Taunus Kreis', 'Rheingau Taunus'];
        yield 'unchanged canonical name' => ['Rheingau Taunus', 'Rheingau Taunus'];
        yield 'leading Leitstelle prefix' => ['Leitstelle Nord', 'Nord'];
        yield 'leading Kreis prefix' => ['Kreis Groß-Gerau', 'Groß-Gerau'];
        // #2109: the city and the district of Offenbach have separate Leitstellen and stay separate areas.
        yield 'district of Offenbach as in Zuweisung durch' => ['Leitstelle Kreis Offenbach (Disponent)', 'Kreis Offenbach'];
        yield 'district of Offenbach without Leitstelle' => ['Kreis Offenbach', 'Kreis Offenbach'];
        yield 'district of Offenbach as Landkreis' => ['Landkreis Offenbach', 'Kreis Offenbach'];
        yield 'district of Offenbach with trailing Kreis' => ['Offenbach - Kreis', 'Kreis Offenbach'];
        yield 'city of Offenbach' => ['Leitstelle Offenbach (Disponent)', 'Offenbach'];
        yield 'city of Offenbach, Kreis only in the role suffix' => ['Leitstelle Offenbach (Kreis)', 'Offenbach'];
        yield 'Kassel stays one area' => ['Leitstelle Kreis Kassel', 'Kassel'];
        yield 'parenthetical suffix' => ['Frankfurt (Main)', 'Frankfurt'];
        yield 'trailing dash Kreis suffix' => ['Main-Taunus - Kreis', 'Main-Taunus'];
        yield 'null' => [null, null];
        yield 'empty string' => ['', null];
        yield 'whitespace only' => ['   ', null];
        yield 'disponent plain' => ['Leitstelle Schwalm-Eder (Disponent)', 'Schwalm-Eder'];
        yield 'disponent5' => ['Leitstelle Kassel (Disponent5)', 'Kassel'];
        yield 'disponent-gi' => ['Leitstelle Gießen (Disponent-Gi)', 'Gießen'];
        yield 'zlst-disponent' => ['Leitstelle Lahn-Dill-Kreis (ZLST-Disponent)', 'Lahn-Dill'];
        yield 'disponent mtk variant' => ['Leitstelle Main-Taunus (Disponent - MTK)', 'Main-Taunus'];
        yield 'c4 schnittstelle' => ['Leitstelle Marburg-Biedenkopf (Schnittstelle Einsatzleitsystem ISE C4)', 'Marburg-Biedenkopf'];
        yield 'berlin disponent account' => ['Berlin (Disponent)', 'Berlin'];
        yield 'test area account' => ['Test Area (Disponent)', 'Test Area'];
        yield 'leading underscore kommunale regionalleitstelle' => ['_Kommunale Regionalleitstelle Göttingen', 'Göttingen'];
        yield 'leading underscore zentrale leitstelle landkreis' => ['_Zentrale Leitstelle Landkreis Eichsfeld', 'Eichsfeld'];
        yield 'leading underscore integrierte leitstelle' => ['_Integrierte Leitstelle Schweinfurt', 'Schweinfurt'];
        yield 'integrierte leitstelle without underscore' => ['Integrierte Leitstelle Northeim', 'Northeim'];
        yield 'bayerischer untermain schichtfuehrer' => ['Integrierte Leitstelle Bayerischer Untermain (Schichtführer)', 'Bayerischer Untermain'];
        yield 'bayerischer untermain disponentin' => ['Integrierte Leitstelle Bayerischer Untermain (Disponentin)', 'Bayerischer Untermain'];
        yield 'bayerischer untermain ausbildungsbeauftragter' => ['Integrierte Leitstelle Bayerischer Untermain (Ausbildungsbeauftragter)', 'Bayerischer Untermain'];
        yield 'schweinfurt disponent' => ['Integrierte Leitstelle Schweinfurt (Disponent)', 'Schweinfurt'];
        yield 'frankfurt fuehrungsstab' => ['Frankfurt Führungsstab', 'Frankfurt'];
        yield 'bergstrasse fuehrungsstab' => ['Bergstraße Führungsstab', 'Bergstraße'];
        yield 'nbsp and extra spaces' => ["  Frankfurt\u{00A0}Führungsstab  ", 'Frankfurt'];
        yield 'leading underscores only' => ['___', null];
    }
}
