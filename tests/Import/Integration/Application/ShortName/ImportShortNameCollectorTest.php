<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\ShortName;

use App\Allocation\Application\Hospital\ShortName\ShortNameObservation;
use App\Import\Application\Contracts\ImportSourceFileReaderInterface;
use App\Import\Application\Factory\RowReaderFactory;
use App\Import\Application\Service\ImportFileStorage;
use App\Import\Application\ShortName\ImportShortNameCollector;
use App\Import\Domain\Enum\ImportType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Counting the short names of stored files (#2646) with the import's CSV reader; no database.
 */
final class ImportShortNameCollectorTest extends KernelTestCase
{
    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->directory = self::getContainer()->getParameter('app.imports_base_dir').'/short-names-test';
        new Filesystem()->mkdir($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testCountsNamesPerHospitalAndSkipsMissingFiles(): void
    {
        // File 1: "KH Nord" twice plus one spelling that normalises to it, "KKH Süd" once, one empty name.
        $first = $this->csv('first.csv', ['KH Nord', 'KH Nord', ' kh  nord ', 'KKH Süd', '']);
        $second = $this->csv('second.csv', ['KH Nord']);
        $collector = $this->collector([
            ['id' => 1, 'hospital_id' => 7, 'type' => ImportType::ALLOCATION, 'file_path' => $first, 'short_name_report' => null],
            ['id' => 2, 'hospital_id' => 7, 'type' => ImportType::ALLOCATION, 'file_path' => $second, 'short_name_report' => null],
            ['id' => 3, 'hospital_id' => 8, 'type' => ImportType::ALLOCATION, 'file_path' => $this->directory.'/missing.csv', 'short_name_report' => null],
        ]);

        $collection = $collector->collect();

        self::assertEquals([
            new ShortNameObservation(7, 'KH Nord', 2, 4),
            new ShortNameObservation(7, 'KKH Süd', 1, 1),
        ], $collection->observations);
        self::assertSame([2, 1], [$collection->filesRead, $collection->filesMissing]);
    }

    /**
     * The last piece of a torn remark holds a timestamp in the short name column (#3492).
     */
    public function testAPieceOfATornRemarkGivesNoShortName(): void
    {
        $path = $this->directory.'/torn.csv';
        file_put_contents($path, "Versorgungsgebiet;Krankenhaus-Kurzname\n6;KH Nord\n<br />Ende;07.03.2026 03:45\n");

        $collection = $this->collector([
            ['id' => 1, 'hospital_id' => 7, 'type' => ImportType::CLOSURE, 'file_path' => $path, 'short_name_report' => null],
        ])->collect();

        self::assertEquals([new ShortNameObservation(7, 'KH Nord', 1, 1)], $collection->observations);
    }

    /**
     * @param list<string> $shortNames
     */
    private function csv(string $file, array $shortNames): string
    {
        $path = $this->directory.'/'.$file;
        $lines = ['"Krankenhaus-Kurzname";"Alter"'];
        foreach ($shortNames as $shortName) {
            $lines[] = \sprintf('"%s";"50"', $shortName);
        }
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /**
     * @param list<array{id: int, hospital_id: int, type: ImportType, file_path: string, short_name_report: null}> $files
     */
    private function collector(array $files): ImportShortNameCollector
    {
        $sourceFiles = self::createStub(ImportSourceFileReaderInterface::class);
        $sourceFiles->method('sourceFiles')->willReturn($files);

        return new ImportShortNameCollector(
            $sourceFiles,
            self::getContainer()->get(ImportFileStorage::class),
            self::getContainer()->get(RowReaderFactory::class),
        );
    }
}
