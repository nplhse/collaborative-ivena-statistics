<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\UI\Http\DTO;

use App\Allocation\UI\Http\DTO\AllocationQueryParametersDTO;
use App\Allocation\UI\Http\DTO\AreaListQueryParametersDTO;
use App\Allocation\UI\Http\DTO\HospitalQueryParametersDTO;
use App\Allocation\UI\Http\DTO\MciCaseQueryParametersDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;

final class ListQueryIdRangeTest extends TestCase
{
    private const int TOO_LARGE = 2147483648;

    /** @return iterable<string, array{object, list<string>}> */
    public static function queries(): iterable
    {
        $id = self::TOO_LARGE;
        $text = (string) $id;

        yield 'allocations' => [
            new AllocationQueryParametersDTO(importId: $id, dispatchArea: $id, state: $id, indication: $id, secondaryIndication: $text, secondaryTransport: $text, infection: $text, department: $id, speciality: $id, assignment: $id, occasion: $text, hospital: $id, hospitalFilter: $text),
            ['assignment', 'department', 'dispatchArea', 'hospital', 'hospitalFilter', 'importId', 'indication', 'infection', 'occasion', 'secondaryIndication', 'secondaryTransport', 'speciality', 'state'],
        ];
        yield 'MCI cases' => [
            new MciCaseQueryParametersDTO(importId: $id, hospital: $id, state: $id, dispatchArea: $id, department: $id, speciality: $id, indication: $id, occasion: $text, infection: $text),
            ['department', 'dispatchArea', 'hospital', 'importId', 'indication', 'infection', 'occasion', 'speciality', 'state'],
        ];
        yield 'hospitals' => [new HospitalQueryParametersDTO(dispatchArea: $id, state: $id), ['dispatchArea', 'state']];
        yield 'dispatch areas' => [new AreaListQueryParametersDTO(state: $id), ['state']];
    }

    /** @param list<string> $expected */
    #[DataProvider('queries')]
    public function testIdsAboveTheRangeOfTheDatabaseAreInvalid(object $query, array $expected): void
    {
        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($query);
        $paths = array_map(static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(), iterator_to_array($violations));
        sort($paths);

        self::assertSame($expected, $paths);
    }
}
