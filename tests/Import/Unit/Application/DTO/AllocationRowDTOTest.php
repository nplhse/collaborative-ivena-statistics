<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\AllocationRowDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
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

        self::assertGreaterThanOrEqual(9, count($violations));

        $props = array_map(static fn (ConstraintViolationInterface $v): string => $v->getPropertyPath(), iterator_to_array($violations));

        self::assertContains('dispatchArea', $props);
        self::assertContains('hospital', $props);
        self::assertContains('createdAt', $props);
        self::assertContains('arrivalAt', $props);
        self::assertContains('speciality', $props);
        self::assertContains('department', $props);
        self::assertContains('assignment', $props);
        self::assertContains('indication', $props);
        self::assertContains('indicationCode', $props);
    }

    public function testDateTimeFormatIsValidated(): void
    {
        $dto = $this->makeValidDto();
        $dto->createdAt = '2025-01-01 10:00';

        $violations = $this->validator->validate($dto);
        $hasCreatedFormatViolation = false;

        foreach ($violations as $v) {
            if ('createdAt' === $v->getPropertyPath()) {
                $hasCreatedFormatViolation = true;
                break;
            }
        }
        self::assertTrue($hasCreatedFormatViolation, (string) $violations);

        $dto->createdAt = '01.01.2025 10:00';

        $violations = $this->validator->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    public function testArrivalBeforeCreatedYieldsClassLevelViolation(): void
    {
        $dto = $this->makeValidDto();
        $dto->createdAt = '01.01.2025 10:00';
        $dto->arrivalAt = '01.01.2025 09:59';

        $violations = $this->validator->validate($dto);
        $hasArrivalViolation = false;

        self::assertGreaterThanOrEqual(1, count($violations));

        foreach ($violations as $v) {
            if ('arrivalAt' === $v->getPropertyPath()) {
                $hasArrivalViolation = true;
                break;
            }
        }

        self::assertTrue($hasArrivalViolation, (string) $violations);
    }

    #[DataProvider('ageProvider')]
    public function testAgeValidation(?int $age, bool $isValid): void
    {
        $dto = $this->makeValidDto();
        $dto->age = $age;

        $violations = $this->validator->validate($dto);

        if ($isValid) {
            self::assertCount(0, $violations);
        } else {
            $hasAgeViolation = false;

            foreach ($violations as $v) {
                if ('age' === $v->getPropertyPath()) {
                    $hasAgeViolation = true;
                    break;
                }
            }

            self::assertTrue($hasAgeViolation);
        }
    }

    /**
     * @return iterable<array{0: int|null, 1: bool}>
     */
    public static function ageProvider(): iterable
    {
        yield 'null is not allowed' => [null, false];
        yield 'Negative is invalid' => [-1, false];
        yield 'Zero (infant under one year) is valid' => [0, true];
        yield 'One is valid' => [1, true];
        yield 'In Between is valid' => [50, true];
        yield 'Maximum is valid' => [99, true];
        yield 'Too large is invalid' => [100, false];
    }

    #[DataProvider('transportProvider')]
    public function testTransportChoice(?string $value, bool $isValid): void
    {
        $dto = $this->makeValidDto();
        $dto->transportType = $value;

        $violations = $this->validator->validate($dto);

        if ($isValid) {
            self::assertCount(0, $violations);
        } else {
            self::assertContains('transportType', array_map(static fn (ConstraintViolationInterface $v): string => $v->getPropertyPath(), iterator_to_array($violations)), (string) $violations
            );
        }
    }

    public function testSecondaryIndicationFieldsOptional(): void
    {
        $dto = $this->makeValidDto();
        $dto->secondaryIndicationCode = null;
        $dto->secondaryIndication = null;

        self::assertCount(0, $this->validator->validate($dto));
    }

    public function testCaseIdAndNotesAreOptional(): void
    {
        $dto = $this->makeValidDto();

        self::assertCount(0, $this->validator->validate($dto));
    }

    public function testNotesMaxLengthIsValidated(): void
    {
        $dto = $this->makeValidDto();
        $dto->notes = str_repeat('a', 256);

        $violations = $this->validator->validate($dto);
        $paths = array_map(static fn (ConstraintViolationInterface $v): string => $v->getPropertyPath(), iterator_to_array($violations));

        self::assertContains('notes', $paths);
    }

    public function testSecondaryIndicationCodeOutOfRangeFails(): void
    {
        $dto = $this->makeValidDto();
        $dto->secondaryIndicationCode = 50;
        $dto->secondaryIndication = 'Some text';

        $violations = $this->validator->validate($dto);
        $paths = array_map(static fn (ConstraintViolationInterface $v): string => $v->getPropertyPath(), iterator_to_array($violations));

        self::assertContains('secondaryIndicationCode', $paths);
    }

    /**
     * @return iterable<array{0: string|null, 1: bool}>
     */
    public static function transportProvider(): iterable
    {
        yield 'null is allowed' => [null, true];
        yield 'Valid value' => ['G', true];
        yield 'Invalid value' => ['Flugtaxi', false];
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

        $messages = [];
        foreach ($this->validator->validate($dto) as $violation) {
            $messages[$violation->getPropertyPath()] = (string) $violation->getMessageTemplate();
        }

        self::assertSame([
            'urgency' => 'import.reject.pzc_missing',
            'department' => 'import.reject.department_missing',
            'indicationCode' => 'import.reject.pzc_missing',
            'indication' => 'import.reject.indication_missing',
        ], $messages);
    }
}
