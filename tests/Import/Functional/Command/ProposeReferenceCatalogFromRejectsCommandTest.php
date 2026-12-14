<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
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
use Symfony\Component\Filesystem\Path;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class ProposeReferenceCatalogFromRejectsCommandTest extends KernelTestCase
{
    use Factories;

    private ?string $writtenDir = null;

    #[\Override]
    protected function tearDown(): void
    {
        if (null !== $this->writtenDir) {
            new Filesystem()->remove($this->writtenDir);
        }

        parent::tearDown();
    }

    public function testWritesTheReportAndTheImportsToRequeue(): void
    {
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['name' => 'Propose Hospital']),
            'createdBy' => UserFactory::createOne(['username' => 'admin']),
            'filePath' => 'var/imports/kassel.csv',
        ]);
        $this->persistReject(
            $import,
            'REF_NOT_FOUND | Reference not found for "department" | field=department | value="Chir. Überwachung"',
            ['fachbereich' => 'Chir. Überwachung'],
            11,
        );
        $outputDir = sys_get_temp_dir().'/reference-from-rejects-'.bin2hex(random_bytes(4));
        $tester = $this->commandTester();

        $exitCode = $tester->execute(['--output-dir' => $outputDir]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertFileDoesNotExist($outputDir.'/catalog.yaml');
        $report = (string) file_get_contents($outputDir.'/report.md');
        self::assertStringContainsString('| department | Chir. Überwachung | 1 | var/imports/kassel.csv |', $report);
        self::assertStringContainsString('admin pages', $report);
        self::assertSame((string) $import->getId(), trim((string) file_get_contents($outputDir.'/requeue-import-ids.txt')));
        $requeue = (string) file_get_contents($outputDir.'/requeue-imports.md');
        self::assertStringContainsString(\sprintf('| %d | Propose Hospital | var/imports/kassel.csv | 1 |', $import->getId()), $requeue);
    }

    public function testResolvesARelativeOutputPathAndPassesTheMinCount(): void
    {
        $import = ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(),
            'createdBy' => UserFactory::createOne(['username' => 'admin']),
            'filePath' => 'var/imports/once.csv',
        ]);
        $this->persistReject(
            $import,
            'REF_NOT_FOUND | Reference not found for "speciality" | field=speciality | value="Nuklearmedizin"',
            ['fachgebiet' => 'Nuklearmedizin'],
            1,
        );
        $relative = 'var/export/reference-from-rejects-test-'.bin2hex(random_bytes(4));
        $tester = $this->commandTester();
        $this->writtenDir = Path::join((string) self::getContainer()->getParameter('kernel.project_dir'), $relative);

        $exitCode = $tester->execute(['--output-dir' => $relative, '--min-count' => '2']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Proposed catalog values: 0', $tester->getDisplay());
        self::assertFileExists($this->writtenDir.'/report.md');
        self::assertStringNotContainsString('Nuklearmedizin', (string) file_get_contents($this->writtenDir.'/report.md'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function persistReject(Import $import, string $message, array $row, int $lineNumber): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setMessages([$message]);
        $reject->setRow($row);
        $reject->setLineNumber($lineNumber);
        $em->persist($reject);
        $em->flush();
    }

    private function commandTester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('app:reference:propose-from-rejects'));
    }
}
