<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Unit\Pattern\Application;

use App\DataFixtures\Pattern\Application\DefaultPatternPackage;
use App\DataFixtures\Pattern\Application\InvalidPatternPackageException;
use App\DataFixtures\Pattern\Application\PatternSet;
use App\DataFixtures\Pattern\Application\PatternSetLoader;
use App\DataFixtures\Pattern\Package\PatternPackage;
use App\Tests\DataFixtures\Unit\Pattern\Package\PatternPackageTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The pattern source setting: `defaults`, a file name in var/patterns/ or a path (#883).
 */
final class PatternSetLoaderTest extends PatternPackageTestCase
{
    private string $projectDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/pattern-loader-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->projectDir);
    }

    #[DataProvider('defaultSettings')]
    public function testDefaultsAndAnEmptySettingSelectTheCodeDefaults(string $setting): void
    {
        $set = new PatternSetLoader($this->reader(), $this->projectDir)->load($setting);

        self::assertTrue($set->isDefaults());
        self::assertSame(PatternSet::DEFAULTS, $set->source);
    }

    public function testAFileNameIsReadFromVarPatterns(): void
    {
        $package = $this->tunedPackage();
        $loader = new PatternSetLoader($this->reader(), $this->projectDir);

        $set = $loader->load('tuned.json');

        self::assertSame($package->meta->checksum->value, $set->source);
    }

    public function testAPackageIsReadOncePerPath(): void
    {
        $this->tunedPackage();
        $loader = new PatternSetLoader($this->reader(), $this->projectDir);
        $set = $loader->load('tuned.json');

        self::assertSame($set, $loader->load($this->projectDir.'/var/patterns/tuned.json'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function defaultSettings(): iterable
    {
        yield 'defaults' => ['defaults'];
        yield 'empty' => [' '];
    }

    public function testAnInvalidPackageFailsWithEveryProblem(): void
    {
        $data = $this->defaultsData();
        $data['indication_groups']['332']['departments'] = ['Kardiologie' => 1.0];
        $data['fallback_group'] = '9';
        new Filesystem()->dumpFile($this->projectDir.'/var/patterns/broken.json', $this->encode($data));
        $loader = new PatternSetLoader($this->reader(), $this->projectDir);

        $this->expectException(InvalidPatternPackageException::class);
        $this->expectExceptionMessageMatches('~^'.preg_quote($this->projectDir.'/var/patterns/broken.json is not a valid pattern package (2 problem(s)', '~').'.*indication_groups\.332\.departments\.Kardiologie.*fallback_group~s');

        $loader->load('broken.json');
    }

    public function testAMissingFileFails(): void
    {
        $this->expectException(InvalidPatternPackageException::class);
        $this->expectExceptionMessageIsOrContains('File not found');

        new PatternSetLoader($this->reader(), $this->projectDir)->load('missing.json');
    }

    /**
     * Writes the code defaults as `var/patterns/tuned.json`.
     */
    private function tunedPackage(): PatternPackage
    {
        $package = $this->writer()->seal(DefaultPatternPackage::build(new \DateTimeImmutable('2026-10-01T00:00:00+00:00')));
        $this->writer()->write($this->projectDir.'/var/patterns/tuned.json', $package);

        return $package;
    }
}
