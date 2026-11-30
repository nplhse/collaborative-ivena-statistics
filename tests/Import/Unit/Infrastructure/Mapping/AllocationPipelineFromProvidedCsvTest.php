<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Mapping;

use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Infrastructure\Adapter\SplCsvRowReader;
use App\Import\Infrastructure\Adapter\SplCsvStreamFactory;
use App\Import\Infrastructure\Charset\EncodingDetector;
use App\Import\Infrastructure\Mapping\AllocationRowMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

/**
 * Reads the sample allocation CSV, maps each row and validates the DTO, as the import does.
 */
final class AllocationPipelineFromProvidedCsvTest extends TestCase
{
    private const string FIXTURE_PATH = __DIR__.'/../../../Fixtures/allocation_import_sample.csv';

    private AllocationRowMapper $mapper;

    /** @var list<array<string, string>> */
    private array $rows = [];

    protected function setUp(): void
    {
        $this->mapper = new AllocationRowMapper();
        $this->rows = $this->loadRows();
    }

    public function testRow1IsValidAndMapsFields(): void
    {
        $row = $this->rows[0];

        [$dto, $violationPaths] = $this->runPipeline($row);

        self::assertSame([], $violationPaths);
        self::assertSame('07.01.2025 10:19', $dto->createdAt);
        self::assertSame('07.01.2025 13:14', $dto->arrivalAt);
        self::assertSame('F', $dto->gender);
        self::assertSame(74, $dto->age);
        self::assertSame('G', $dto->transportType);
        self::assertSame(123, $dto->indicationCode);
        self::assertSame('Test Indication', $dto->indication);
    }

    public function testRow2GenderDBecomesXAndIsValid(): void
    {
        $row = $this->rows[1];

        [$dto, $violationPaths] = $this->runPipeline($row);

        self::assertSame([], $violationPaths);
        self::assertSame('X', $dto->gender);
        self::assertSame('G', $dto->transportType);
        self::assertSame('02.03.2025 15:09', $dto->createdAt);
        self::assertSame('02.03.2025 16:43', $dto->arrivalAt);
    }

    /**
     * #127: age 100 is outside the accepted range and rejects the row.
     */
    public function testRow3InvalidAgeAboveRangeButTransportIsMapped(): void
    {
        $row = $this->rows[2];

        [$dto, $violationPaths] = $this->runPipeline($row);

        self::assertSame(['age'], $violationPaths);
        self::assertSame(100, $dto->age);
        self::assertSame('G', $dto->transportType);
    }

    public function testRow4ValidCrossDayArrival(): void
    {
        $row = $this->rows[3];

        [$dto, $violationPaths] = $this->runPipeline($row);

        self::assertSame([], $violationPaths);
        self::assertSame('08.01.2025 01:10', $dto->createdAt);
        self::assertSame('09.01.2025 01:12', $dto->arrivalAt);
        self::assertSame('A', $dto->transportType);
    }

    public function testRow5CreatedatPrefersErstellungsdatumAndIsValid(): void
    {
        $row = $this->rows[4];

        [$dto, $violationPaths] = $this->runPipeline($row);

        self::assertSame([], $violationPaths);
        self::assertSame('11.02.2025 08:02', $dto->createdAt);
        self::assertSame('11.02.2025 09:33', $dto->arrivalAt);
        self::assertSame('G', $dto->transportType);
    }

    #[DataProvider('transportProvider')]
    public function testTransportVariants(string $input, ?string $expected): void
    {
        $row = [...$this->rows[0], 'transportmittel' => $input];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame($expected, $dto->transportType);
    }

    /**
     * @return iterable<string, array{string, 'G'|'A'|null}>
     */
    public static function transportProvider(): iterable
    {
        yield 'Boden (lower)' => ['boden', 'G'];
        yield 'Boden (mixed)' => ['BoDeN', 'G'];
        yield 'Luft (upper)' => ['LUFT', 'A'];
        yield 'Alias RTW → Boden' => ['RTW', 'G'];
        yield 'Unknown → null' => ['Heli', null];
        yield 'Empty → null' => ['', null];
    }

    #[DataProvider('genderProvider')]
    public function testGenderVariants(string $input, string $expected): void
    {
        $row = [...$this->rows[0], 'geschlecht' => $input];

        $dto = $this->mapper->mapAssoc($row);

        self::assertSame($expected, $dto->gender);
    }

    /**
     * @return iterable<string, array{string, 'M'|'F'|'X'}>
     */
    public static function genderProvider(): iterable
    {
        yield 'm' => ['m', 'M'];
        yield 'w' => ['w', 'F'];
        yield 'd' => ['d', 'X'];
        yield 'x' => ['x', 'X'];
        yield 'empty' => ['', 'X'];
    }

    /**
     * @return list<array<string, string>>
     */
    private function loadRows(): array
    {
        $reader = new SplCsvRowReader(
            new \SplFileObject(self::FIXTURE_PATH, 'r'),
            new EncodingDetector(),
            new SplCsvStreamFactory(new NullLogger()),
            encodingHint: 'UTF-8',
            delimiter: ';',
            enclosure: '"',
        );

        return iterator_to_array($reader->rowsAssoc(), preserve_keys: false);
    }

    /**
     * Maps the row and validates the DTO; returns the DTO and the property paths of all violations.
     *
     * @param array<string, string> $row
     *
     * @return array{AllocationRowDTO, list<string>}
     */
    private function runPipeline(array $row): array
    {
        $dto = $this->mapper->mapAssoc($row);
        $violations = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator()
            ->validate($dto);

        $paths = array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array($violations),
        );

        return [$dto, array_values($paths)];
    }
}
