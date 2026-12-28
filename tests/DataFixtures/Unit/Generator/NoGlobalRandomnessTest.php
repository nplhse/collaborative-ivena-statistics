<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Generator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The generator draws only from seeded streams (ADR 022). Global random functions would make the
 * data depend on what else was generated before, or on nothing at all.
 */
final class NoGlobalRandomnessTest extends TestCase
{
    /** Generator code of the application and of the plugins' synthetic data (#1300); patterns for glob(). */
    private const array DIRECTORIES = [
        'src/DataFixtures/Allocation',
        'src/DataFixtures/Generator',
        'src/DataFixtures/Pattern',
        'plugins/*/src/DataFixtures',
    ];

    private const string FORBIDDEN = '/(?<![\w>:$])(mt_srand|mt_rand|mt_getrandmax|random_int|rand|srand|shuffle|str_shuffle|array_rand|lcg_value)\s*\(/';

    public function testTheGeneratorUsesNoGlobalRandomFunctions(): void
    {
        $root = \dirname(__DIR__, 4).'/';
        $found = [];

        foreach (array_merge(...array_map(static fn (string $pattern): array => glob($root.$pattern, \GLOB_ONLYDIR) ?: [], self::DIRECTORIES)) as $directory) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                    continue;
                }
                foreach (file($file->getPathname()) ?: [] as $number => $line) {
                    if (1 === preg_match(self::FORBIDDEN, $line, $match)) {
                        $found[] = sprintf('%s:%d %s()', substr($file->getPathname(), \strlen($root)), $number + 1, $match[1]);
                    }
                }
            }
        }

        self::assertSame([], $found, 'Use a stream from RandomStreams instead.');
    }

    #[DataProvider('lines')]
    public function testThePatternFindsTheForbiddenCalls(string $line, int $matches): void
    {
        self::assertSame($matches, preg_match(self::FORBIDDEN, $line));
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function lines(): iterable
    {
        yield 'mt_rand' => ['$x = mt_rand(0, 3);', 1];
        yield 'random_int' => ['return random_int(1, 2);', 1];
        yield 'a randomizer' => ['$random->getInt(0, 3);', 0];
        yield 'a method name' => ['private function shuffleRows(): void', 0];
    }
}
