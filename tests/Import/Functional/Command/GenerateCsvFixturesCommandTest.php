<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The command writes into a temporary directory, so a test run never rewrites the tracked fixtures that the encoding
 * unit tests read (#2014). The output must match those fixtures byte for byte.
 */
final class GenerateCsvFixturesCommandTest extends KernelTestCase
{
    private const array FIXTURES = ['utf8.csv', 'utf8_bom.csv', 'iso8859_1.csv'];

    private string $outputDir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->outputDir = sys_get_temp_dir().'/encoding-csv-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->outputDir);
        parent::tearDown();
    }

    public function testGeneratesTheCommittedFixturesIntoTheGivenDirectory(): void
    {
        $tracked = $this->trackedFixtures();

        $exitCode = $this->tester()->execute(['--output-dir' => $this->outputDir]);

        self::assertSame(Command::SUCCESS, $exitCode);
        foreach (self::FIXTURES as $file) {
            self::assertSame(bin2hex($tracked[$file]), bin2hex((string) file_get_contents($this->outputDir.'/'.$file)), $file.' matches the committed fixture');
        }
        self::assertSame($tracked, $this->trackedFixtures(), 'the tracked fixtures stay untouched');
    }

    public function testTheEncodingsDifferOnlyInBomAndUmlauts(): void
    {
        $this->tester()->execute(['--output-dir' => $this->outputDir]);

        $utf8 = (string) file_get_contents($this->outputDir.'/utf8.csv');
        self::assertSame("\xEF\xBB\xBF".$utf8, file_get_contents($this->outputDir.'/utf8_bom.csv'));
        // "Straße" in ISO-8859-1: ß is the single byte 0xDF.
        self::assertStringStartsWith("Stra\xDFe;", (string) file_get_contents($this->outputDir.'/iso8859_1.csv'));
        self::assertStringStartsWith('Straße;', $utf8);
    }

    private function tester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester(new Application($kernel)->find('app:dev:generate-encoding-csv'));
    }

    /**
     * @return array<string, string> file name => bytes
     */
    private function trackedFixtures(): array
    {
        $projectDir = self::getContainer()->getParameter('kernel.project_dir');
        self::assertIsString($projectDir);
        $bytes = [];
        foreach (self::FIXTURES as $file) {
            $bytes[$file] = (string) file_get_contents($projectDir.'/tests/Import/Fixtures/csv/'.$file);
        }

        return $bytes;
    }
}
