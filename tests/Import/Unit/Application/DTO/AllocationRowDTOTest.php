<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\AllocationRowDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AllocationRowDTOTest extends TestCase
{
    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        $this->validator = Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }

    private function makeValidDto(): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();
        $dto->dispatchArea = 'Leitstelle Test';
        $dto->hospital = 'Test Hospital';
        $dto->createdAt = '01.01.2025 10:00';
        $dto->arrivalAt = '01.01.2025 10:30';
        $dto->gender = 'M';
        $dto->age = 42;
        $dto->requiresResus = true;
        $dto->requiresCathlab = false;
        $dto->isCPR = false;
        $dto->isVentilated = false;
        $dto->isShock = false;
        $dto->isPregnant = false;
        $dto->isWorkAccident = false;
        $dto->isWithPhysician = true;
        $dto->transportType = 'G';
        $dto->urgency = 1;
        $dto->speciality = 'Test Speciality';
        $dto->department = 'Test Department';
        $dto->departmentWasClosed = false;
        $dto->assignment = 'Patient';
        $dto->occasion = 'aus Arztpraxis';
        $dto->secondaryTransport = null;
        $dto->infection = '4MRGN';
        $dto->indicationCode = 123;
        $dto->indication = 'TestIndication';

        return $dto;
    }

    public function testValidDtoProducesNoViolations(): void
    {
        $dto = $this->makeValidDto();

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testRequiredFieldsCauseViolations(): void
    {
        $dto = $this->makeValidDto();
        $dto->dispatchArea = '';
        $dto->hospital = '';
        $dto->createdAt = '';
        $dto->arrivalAt = '';
        $dto->speciality = '';
        $dto->department = '';
        $dto->assignment = '';
        $dto->indication = '';
        $dto->indicationCode = null;

        $violations = $this->validator->validate($dto);

        $paths = $this->propertyPaths($violations);
        self::assertGreaterThanOrEqual(9, count($violations));
        self::assertContains('dispatchArea', $paths);
        self::assertContains('hospital', $paths);
        self::assertContains('createdAt', $paths);
        self::assertContains('arrivalAt', $paths);
        self::assertContains('speciality', $paths);
        self::assertContains('department', $paths);
        self::assertContains('assignment', $paths);
        self::assertContains('indication', $paths);
        self::assertContains('indicationCode', $paths);
    }

    public function testDateTimeInAnotherFormatIsRejected(): void
    {
        $dto = $this->makeValidDto();
        $dto->createdAt = '2025-01-01 10:00';

        $violations = $this->validator->validate($dto);

        self::assertContains('createdAt', $this->propertyPaths($violations), (string) $violations);
    }

    /**
     * #1980: an arrival before the allocation time is no reason to reject the row, at any distance.
     */
    #[DataProvider('arrivalBeforeCreationProvider')]
    public function testArrivalBeforeCreatedIsAccepted(string $arrivalAt): void
    {
        $dto = $this->makeValidDto();
        $dto->createdAt = '01.01.2025 10:00';
        $dto->arrivalAt = $arrivalAt;

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function arrivalBeforeCreationProvider(): iterable
    {
        yield '1 minute before' => ['01.01.2025 09:59'];
        yield '1 hour before' => ['01.01.2025 09:00'];
        yield '1 day before' => ['31.12.2024 10:00'];
    }

    #[DataProvider('validAgeProvider')]
    public function testValidAgeIsAccepted(int $age): void
    {
        $dto = $this->makeValidDto();
        $dto->age = $age;

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function validAgeProvider(): iterable
    {
        yield 'Zero (infant under one year) is valid' => [0];
        yield 'One is valid' => [1];
        yield 'In Between is valid' => [50];
        yield 'Maximum is valid' => [99];
    }

    #[DataProvider('invalidAgeProvider')]
    public function testInvalidAgeIsRejected(?int $age): void
    {
        $dto = $this->makeValidDto();
        $dto->age = $age;

        $violations = $this->validator->validate($dto);

        self::assertContains('age', $this->propertyPaths($violations), (string) $violations);
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function invalidAgeProvider(): iterable
    {
        yield 'null is not allowed' => [null];
        yield 'Negative is invalid' => [-1];
        yield 'Too large is invalid' => [100];
    }

    #[DataProvider('validTransportProvider')]
    public function testValidTransportTypeIsAccepted(?string $value): void
    {
        $dto = $this->makeValidDto();
        $dto->transportType = $value;

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    /**
     * @return iterable<string, array{string|null}>
     */
    public static function validTransportProvider(): iterable
    {
        yield 'null is allowed' => [null];
        yield 'Valid value' => ['G'];
    }

    public function testUnknownTransportTypeIsRejected(): void
    {
        $dto = $this->makeValidDto();
        $dto->transportType = 'Flugtaxi';

        $violations = $this->validator->validate($dto);

        self::assertContains('transportType', $this->propertyPaths($violations), (string) $violations);
    }

    public function testSecondaryIndicationFieldsOptional(): void
    {
        $dto = $this->makeValidDto();
        $dto->secondaryIndicationCode = null;
        $dto->secondaryIndication = null;

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations);
    }

    public function testCaseIdAndNotesAreOptional(): void
    {
        $dto = $this->makeValidDto();
        $dto->caseId = null;
        $dto->notes = null;

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations);
    }

    public function testNotesMaxLengthIsValidated(): void
    {
        $dto = $this->makeValidDto();
        $dto->notes = str_repeat('a', 256);

        $violations = $this->validator->validate($dto);

        self::assertContains('notes', $this->propertyPaths($violations));
    }

    public function testSecondaryIndicationCodeOutOfRangeFails(): void
    {
        $dto = $this->makeValidDto();
        $dto->secondaryIndicationCode = 50;
        $dto->secondaryIndication = 'Some text';

        $violations = $this->validator->validate($dto);

        self::assertContains('secondaryIndicationCode', $this->propertyPaths($violations));
    }

    /**
     * #127: values missing in the source row are rejected with a message that says so.
     */
    public function testMissingSourceValuesNameTheCause(): void
    {
        $dto = $this->makeValidDto();
        $dto->urgency = null;
        $dto->indicationCode = null;
        $dto->indication = null;
        $dto->department = null;

        $violations = $this->validator->validate($dto);

        self::assertSame([
            'urgency' => 'import.reject.pzc_missing',
            'department' => 'import.reject.department_missing',
            'indicationCode' => 'import.reject.pzc_missing',
            'indication' => 'import.reject.indication_missing',
        ], $this->messageTemplatesByPath($violations));
    }

    /**
     * @return list<string>
     */
    private function propertyPaths(ConstraintViolationListInterface $violations): array
    {
        return array_values(array_map(
            static fn (ConstraintViolationInterface $violation): string => $violation->getPropertyPath(),
            iterator_to_array($violations),
        ));
    }

    /**
     * @return array<string, string>
     */
    private function messageTemplatesByPath(ConstraintViolationListInterface $violations): array
    {
        $templates = [];
        foreach ($violations as $violation) {
            $templates[$violation->getPropertyPath()] = $violation->getMessageTemplate();
        }

        return $templates;
    }
}
