<?php

declare(strict_types=1);

namespace App\Tests\DataFixtures\Functional\Command;

use App\DataFixtures\Pattern\Application\DefaultPatternPackage;
use App\DataFixtures\Pattern\Package\PatternPackage;
use App\DataFixtures\Pattern\Package\PatternPackageWriter;
use App\DataFixtures\Pattern\Package\SegmentPattern;
use App\Tests\Support\DataFixtures\LoadsFixtureGroups;
use DAMA\DoctrineTestBundle\PHPUnit\ShareSetUpBeforeClassChanges;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * `app:generate:patterns:write-defaults` and `app:generate:patterns:validate` against the synthetic reference catalog.
 */
/**
 * `app:generate:patterns:write-defaults` and `app:generate:patterns:validate` against the synthetic catalog, which the class loads once.
 */
#[ResetDatabase]
#[ShareSetUpBeforeClassChanges]
final class PatternPackageCommandsTest extends KernelTestCase
{
    use LoadsFixtureGroups;

    private string $directory;

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadFixtureGroupsForTheClass(['reference']);
    }

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->directory = sys_get_temp_dir().'/pattern-packages-'.bin2hex(random_bytes(4));
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testTheDefaultsAreWrittenToAFile(): void
    {
        $file = $this->directory.'/defaults.json';

        self::assertSame(Command::SUCCESS, $this->command('app:generate:patterns:write-defaults')->execute(['--output' => $file]));
        self::assertFileExists($file);
    }

    public function testAnExistingFileIsKeptWithoutOverwrite(): void
    {
        $file = $this->writeDefaults();
        $tester = $this->command('app:generate:patterns:write-defaults');

        self::assertSame(Command::FAILURE, $tester->execute(['--output' => $file]));
        self::assertStringContainsString('Pass --overwrite to replace it.', $tester->getDisplay());
        self::assertSame(Command::SUCCESS, $tester->execute(['--output' => $file, '--overwrite' => true]));
    }

    public function testTheWrittenDefaultsPassTheCatalogCheck(): void
    {
        $validate = $this->command('app:generate:patterns:validate');

        self::assertSame(Command::SUCCESS, $validate->execute(['file' => $this->writeDefaults()]), $validate->getDisplay());
        self::assertStringContainsString('is a valid pattern package.', $validate->getDisplay());
    }

    public function testAValueOutsideTheCatalogFailsTheCatalogCheck(): void
    {
        $validate = $this->command('app:generate:patterns:validate');

        self::assertSame(Command::FAILURE, $validate->execute(['file' => $this->writeWithAnUnknownOccasion()]));
        self::assertStringContainsString('cannot serve it', $validate->getDisplay());
        self::assertStringContainsString('Mondfahrt', $validate->getDisplay());
    }

    public function testWithoutTheCatalogCheckOnlyTheFormatIsChecked(): void
    {
        self::assertSame(Command::SUCCESS, $this->command('app:generate:patterns:validate')->execute(['file' => $this->writeWithAnUnknownOccasion(), '--no-catalog' => true]));
    }

    private function writeDefaults(): string
    {
        $file = $this->directory.'/defaults.json';
        $this->command('app:generate:patterns:write-defaults')->execute(['--output' => $file]);

        return $file;
    }

    /**
     * The defaults with the occasion "Mondfahrt" in place of "Verkehrsunfall" in the segment `rural-basic`.
     */
    private function writeWithAnUnknownOccasion(): string
    {
        $file = $this->directory.'/unknown-occasion.json';
        $defaults = DefaultPatternPackage::build(new \DateTimeImmutable('2026-10-01T00:00:00+00:00'));
        $segments = $defaults->segments;
        $rural = $segments['rural-basic'];
        $occasions = [];
        foreach ($rural->occasions as $name => $share) {
            $occasions['Verkehrsunfall' === $name ? 'Mondfahrt' : $name] = $share;
        }
        $segments['rural-basic'] = new SegmentPattern($rural->indications, $occasions, $rural->assignments, $rural->infections, $rural->secondaryTransports, $rural->transportTypes, $rural->hours, $rural->flags, $rural->transportTimeMinutes);
        /** @var PatternPackageWriter $writer */
        $writer = self::getContainer()->get(PatternPackageWriter::class);
        $writer->write($file, $writer->seal(new PatternPackage($defaults->meta, $segments, $defaults->indicationGroups, $defaults->fallbackGroup)));

        return $file;
    }

    private function command(string $name): CommandTester
    {
        return new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find($name));
    }
}
