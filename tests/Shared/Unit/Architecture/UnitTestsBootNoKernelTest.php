<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;

/**
 * Tests under a Unit/ directory boot no kernel (docs/03-development/testing.md).
 *
 * A KernelTestCase in the unit suite also makes the Foundry extension boot the kernel before the test. In the CI unit
 * job, which has no warmed container, that compiles the container under PCOV and loads every service class as a side
 * effect, so the coverage report depended on which tests shared a ParaTest worker (#2230).
 */
final class UnitTestsBootNoKernelTest extends TestCase
{
    public function testNoUnitTestIsAKernelTestCase(): void
    {
        $root = \dirname(__DIR__, 4);
        $offenders = [];

        foreach ($this->unitTestClasses($root) as $class) {
            if (is_subclass_of($class, KernelTestCase::class)) {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders, 'Move these tests to Integration/, or give them a base class without a kernel.');
    }

    /**
     * @return list<class-string>
     */
    private function unitTestClasses(string $root): array
    {
        $finder = new Finder()
            ->files()
            ->in([$root.'/tests', ...glob($root.'/plugins/*/tests', \GLOB_ONLYDIR)])
            ->path('#(^|/)Unit/#')
            ->name('*Test.php');

        $classes = [];
        foreach ($finder as $file) {
            if (1 !== preg_match('/^namespace\s+([^;]+);/m', $file->getContents(), $namespace)) {
                continue;
            }

            $class = $namespace[1].'\\'.$file->getBasename('.php');
            if (class_exists($class)) {
                $classes[] = $class;
            }
        }

        self::assertNotSame([], $classes, 'The finder must see the unit tests.');

        return $classes;
    }
}
