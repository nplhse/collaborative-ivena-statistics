<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator\Application;

use App\DataFixtures\Generator\Application\PatternSource;
use App\DataFixtures\Generator\Application\SyntheticImportMarker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SyntheticImportMarkerTest extends TestCase
{
    private const string HOSPITAL = '058d70f7-a582-5338-aeec-23494cb7ca30';

    private const string PATTERNS = 'abababababababababababababababababababababababababababababababab';

    private const string STRUCTURES = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

    /**
     * #876: the structure part follows a "+" and only when it is not the defaults.
     */
    #[DataProvider('markers')]
    public function testThePathRecordsSeedSourceHospitalAndMonth(SyntheticImportMarker $marker, string $path): void
    {
        self::assertSame($path, $marker->path());
    }

    #[DataProvider('markers')]
    public function testAMarkerIsReadBackFromItsPath(SyntheticImportMarker $marker, string $path): void
    {
        self::assertEquals($marker, SyntheticImportMarker::fromPath($path));
    }

    public function testAStructureSourceAloneKeepsTheDefaultPatterns(): void
    {
        self::assertSame('defaults+'.self::STRUCTURES, new PatternSource(PatternSource::DEFAULTS, self::STRUCTURES)->slot());
    }

    public function testASourceIsReadBackFromItsSlot(): void
    {
        $source = new PatternSource(PatternSource::DEFAULTS, self::STRUCTURES);

        self::assertEquals($source, PatternSource::fromSlot($source->slot()));
    }

    public function testADefaultsStructurePartIsNeverWritten(): void
    {
        self::assertSame('defaults', PatternSource::fromSlot('defaults+defaults')->slot());
    }

    public function testAnInvalidSourceIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new PatternSource('My Package');
    }

    #[DataProvider('otherPaths')]
    public function testOtherPathsAreNoMarker(string $path): void
    {
        self::assertNull(SyntheticImportMarker::fromPath($path));
    }

    #[DataProvider('likeMatches')]
    public function testTheLikePatternMatchesEverySeedAndSourceOfTheMonth(SyntheticImportMarker $marker, bool $matches): void
    {
        $like = SyntheticImportMarker::likeAnySeed(SyntheticImportMarker::ALLOCATIONS, self::HOSPITAL, '2026-09');

        self::assertSame($matches, 1 === preg_match('#^'.str_replace('%', '.*', preg_quote($like, '#')).'$#', $marker->path()));
    }

    /**
     * @return iterable<string, array{SyntheticImportMarker, string}>
     */
    public static function markers(): iterable
    {
        yield 'the default patterns' => [SyntheticImportMarker::allocations(740, self::HOSPITAL, '2026-09'), 'synthetic/allocations/seed-740/defaults/'.self::HOSPITAL.'/2026-09.csv'];
        yield 'a pattern package' => [SyntheticImportMarker::allocations(740, self::HOSPITAL, '2026-09', new PatternSource(self::PATTERNS)), 'synthetic/allocations/seed-740/'.self::PATTERNS.'/'.self::HOSPITAL.'/2026-09.csv'];
        yield 'patterns and structures' => [SyntheticImportMarker::closures(740, self::HOSPITAL, '2026-09', new PatternSource(self::PATTERNS, self::STRUCTURES)), 'synthetic/closures/seed-740/'.self::PATTERNS.'+'.self::STRUCTURES.'/'.self::HOSPITAL.'/2026-09.csv'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPaths(): iterable
    {
        yield 'a fixture file' => ['fixtures/synthetic.csv'];
        yield 'an upload' => ['imports/2026/09/upload.csv'];
        yield 'a seed that is no number' => ['synthetic/allocations/seed-x/defaults/'.self::HOSPITAL.'/2026-09.csv'];
        yield 'three source parts' => ['synthetic/allocations/seed-1/a+b+c/'.self::HOSPITAL.'/2026-09.csv'];
    }

    /**
     * @return iterable<string, array{SyntheticImportMarker, bool}>
     */
    public static function likeMatches(): iterable
    {
        yield 'another seed' => [SyntheticImportMarker::allocations(1, self::HOSPITAL, '2026-09'), true];
        yield 'another source' => [SyntheticImportMarker::allocations(1, self::HOSPITAL, '2026-09', new PatternSource(self::PATTERNS, 'x')), true];
        yield 'another month' => [SyntheticImportMarker::allocations(1, self::HOSPITAL, '2026-10'), false];
    }
}
