<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class AnalyzeImportRejectsCommandTest extends KernelTestCase
{
    use Factories;

    private EntityManagerInterface $em;

    /** @var list<string> output files of this test, removed afterwards */
    private array $outputPaths = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->outputPaths);
        parent::tearDown();
    }

    public function testZeroRejectsWritesCsvWithHeaderOnly(): void
    {
        $output = $this->tempOutputPath('csv');
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['--output' => $output]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFileExists($output);
        $lines = file($output, FILE_IGNORE_NEW_LINES);
        self::assertCount(1, $lines);
        self::assertStringContainsString('Total rejects: 0', $tester->getDisplay());
    }

    public function testPassesTheOptionsToTheAnalysisAndWritesTheChosenFormat(): void
    {
        $import = $this->import();
        $refMessage = 'REF_NOT_FOUND | Reference not found for "speciality" | field=speciality | value="Innere Medizin"';
        $this->persistReject($import, $refMessage, ['fachgebiet' => 'Innere Medizin'], 10);
        $this->persistReject($import, $refMessage, ['fachgebiet' => 'Innere Medizin'], 11);
        $this->persistReject($import, 'createdAt: This value should not be blank.', ['datum_erstellungsdatum' => ''], 12);
        $output = $this->tempOutputPath('json');
        $tester = $this->commandTester();

        $exitCode = $tester->execute([
            '--format' => 'json',
            '--output' => $output,
            '--min-count' => '2',
            '--limit' => '1',
            '--include-examples' => true,
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Total rejects: 3', $tester->getDisplay());
        self::assertStringContainsString('Distinct groups: 1', $tester->getDisplay());
        $content = file_get_contents($output);
        self::assertNotFalse($content);
        self::assertStringContainsString('"field": "speciality"', $content);
        self::assertStringContainsString('fachgebiet', $content, 'the raw row of the example');
        self::assertStringNotContainsString('createdAt', $content);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function persistReject(Import $import, string $message, array $row, int $lineNumber): void
    {
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setMessages([$message]);
        $reject->setRow($row);
        $reject->setLineNumber($lineNumber);

        $this->em->persist($reject);
        $this->em->flush();
    }

    private function import(): Import
    {
        $state = StateFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]),
            'createdBy' => UserFactory::createOne(),
            'filePath' => 'var/imports/sample.csv',
        ]);
    }

    private function commandTester(): CommandTester
    {
        $application = new Application(self::$kernel);
        $command = $application->find('app:import:analyze-rejects');

        return new CommandTester($command);
    }

    private function tempOutputPath(string $extension): string
    {
        $path = sys_get_temp_dir().'/import-reject-analysis-'.bin2hex(random_bytes(6)).'.'.$extension;
        $this->outputPaths[] = $path;

        return $path;
    }
}
