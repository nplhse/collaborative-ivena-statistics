<?php

declare(strict_types=1);

namespace App\Tests\Import\Functional\Command;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Enum\ImportType;
use App\Import\Domain\ValueObject\ImportFileFormatProfile;
use App\Import\Infrastructure\Factory\ImportFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

/**
 * #1993: the report of the export variants per hospital and import type. Fixture: hospital "Alpha" has two closure
 * imports of one variant and one allocation import; hospital "Beta" has one closure import of another variant and one
 * import without a profile.
 */
#[ResetDatabase]
final class ReportImportFormatProfilesCommandTest extends KernelTestCase
{
    use Factories;

    private const string GROUPED_CRLF = 'ISO-8859-1 | line endings CRLF | quoting partial | multi-line records | grouped | 13 columns';

    private const string FLAT_LF = 'UTF-8 with BOM | line endings LF | quoting all | single-line records | flat | 14 columns | unknown: tag';

    /** @var array{alpha: int, beta: int, alphaLastClosure: int} */
    private array $seed;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->seed = $this->seed();
    }

    public function testItCountsTheImportsOfEachVariantPerHospitalAndType(): void
    {
        $tester = $this->commandTester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $exitCode);
        $lines = $this->tableLines($tester->getDisplay());
        self::assertCount(3, $lines);
        self::assertSame(['Alpha', 'Allocation', 'UTF-8 | line endings CRLF | quoting all | single-line records | 13 columns', '1'], \array_slice($lines[0], 0, 4));
        self::assertSame(['Alpha', 'Closure', self::GROUPED_CRLF, '2', '#'.$this->seed['alphaLastClosure'].' (2026-03-02)'], $lines[1]);
        self::assertSame(['Beta', 'Closure', self::FLAT_LF, '1'], \array_slice($lines[2], 0, 4));
        self::assertStringContainsString('Variants: 3. Imports without a format profile: 1.', $tester->getDisplay());
    }

    public function testItFiltersByHospitalAndType(): void
    {
        $tester = $this->commandTester();

        $tester->execute(['--hospital' => (string) $this->seed['alpha'], '--type' => 'closure']);

        $lines = $this->tableLines($tester->getDisplay());
        self::assertCount(1, $lines);
        self::assertSame(['Alpha', 'Closure', self::GROUPED_CRLF, '2'], \array_slice($lines[0], 0, 4));
        self::assertStringContainsString('Imports without a format profile: 0.', $tester->getDisplay());
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $tester = $this->commandTester();

        self::assertSame(Command::INVALID, $tester->execute(['--type' => 'encounter']));
    }

    /**
     * @return array{alpha: int, beta: int, alphaLastClosure: int}
     */
    private function seed(): array
    {
        $alpha = HospitalFactory::createOne(['name' => 'Alpha']);
        $beta = HospitalFactory::createOne(['name' => 'Beta']);
        $grouped = new ImportFileFormatProfile('ISO-8859-1', false, ['crlf' => 5, 'lf' => 0, 'cr' => 0], 8, 4, 60, 4, 2, 5, 300, 3, 13, 0, [], 2);

        $this->import($alpha, ImportType::CLOSURE, '2026-03-01 08:00', $grouped);
        // Same variant with other counts: one line in the report.
        $lastClosure = $this->import($alpha, ImportType::CLOSURE, '2026-03-02 08:00', new ImportFileFormatProfile('ISO-8859-1', false, ['crlf' => 9, 'lf' => 0, 'cr' => 0], 3, 1, 110, 8, 1, 4, 280, 6, 13, 2, [], 1));
        $this->import($alpha, ImportType::ALLOCATION, '2026-03-03 08:00', new ImportFileFormatProfile('UTF-8', false, ['crlf' => 3, 'lf' => 0, 'cr' => 0], 0, 39, 0, 2, 0, 1, 90, 2, 13, 0, [], null));
        $this->import($beta, ImportType::CLOSURE, '2026-03-04 08:00', new ImportFileFormatProfile('UTF-8', true, ['crlf' => 0, 'lf' => 3, 'cr' => 0], 0, 42, 0, 2, 0, 1, 70, 2, 14, 0, ['tag'], 0));
        $this->import($beta, ImportType::CLOSURE, '2026-03-05 08:00', null);

        return ['alpha' => (int) $alpha->getId(), 'beta' => (int) $beta->getId(), 'alphaLastClosure' => $lastClosure];
    }

    private function import(object $hospital, ImportType $type, string $createdAt, ?ImportFileFormatProfile $profile): int
    {
        $id = (int) ImportFactory::createOne(['hospital' => $hospital, 'type' => $type, 'createdAt' => new \DateTimeImmutable($createdAt)])->getId();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $import = $em->find(Import::class, $id);
        self::assertInstanceOf(Import::class, $import);
        $import->applyFormatProfile($profile);
        $em->flush();

        return $id;
    }

    /**
     * @return list<list<string>> cells of the table body
     */
    private function tableLines(string $display): array
    {
        $lines = [];
        $header = true;
        foreach (explode("\n", $display) as $line) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '-') || !str_contains($line, '  ')) {
                continue;
            }
            if ($header) {
                $header = false;
                continue;
            }
            $lines[] = array_values(array_filter(array_map(trim(...), preg_split('/\s{2,}/', $line) ?: []), static fn (string $cell): bool => '' !== $cell));
        }

        return $lines;
    }

    private function commandTester(): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);

        return new CommandTester(new Application($kernel)->find('app:import:format-profiles'));
    }
}
