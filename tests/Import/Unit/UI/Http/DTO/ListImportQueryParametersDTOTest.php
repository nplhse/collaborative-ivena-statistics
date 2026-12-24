<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\UI\Http\DTO;

use App\Import\UI\Http\DTO\ListImportQueryParametersDTO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Validator\Validation;

final class ListImportQueryParametersDTOTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testDefaultCreatedFromIsFirstOfJanuary2017(): void
    {
        $dto = new ListImportQueryParametersDTO();

        self::assertSame('2017-01-01', $dto->createdFrom);
        self::assertTrue($dto->isDefaultCreatedFrom());
    }

    public function testDefaultCreatedUntilIsToday(): void
    {
        self::mockTime('2026-03-15 10:00:00');

        $dto = new ListImportQueryParametersDTO();

        self::assertSame('2026-03-15', $dto->createdUntil);
        self::assertTrue($dto->isDefaultCreatedUntil());
    }

    public function testExplicitDatesOverrideDefaults(): void
    {
        $dto = new ListImportQueryParametersDTO(
            createdFrom: '2020-06-15',
            createdUntil: '2021-01-01',
        );

        self::assertSame('2020-06-15', $dto->createdFrom);
        self::assertSame('2021-01-01', $dto->createdUntil);
        self::assertFalse($dto->isDefaultCreatedFrom());
        self::assertFalse($dto->isDefaultCreatedUntil());
    }

    public function testIdsAboveTheRangeOfTheDatabaseAreInvalid(): void
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()
            ->validate(new ListImportQueryParametersDTO(hospitalId: '2147483648', ownerId: '2147483648', batch: '2147483648'));

        self::assertCount(3, $violations);
    }
}
