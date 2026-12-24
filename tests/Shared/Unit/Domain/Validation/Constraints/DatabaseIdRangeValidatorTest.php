<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Domain\Validation\Constraints;

use App\Shared\Domain\Validation\Constraints\DatabaseIdRange;
use App\Shared\Domain\Validation\Constraints\DatabaseIdRangeValidator;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<DatabaseIdRangeValidator>
 */
final class DatabaseIdRangeValidatorTest extends ConstraintValidatorTestCase
{
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['none'])]
    #[TestWith(['2147483647'])]
    public function testOtherValuesAreLeftToTheOtherConstraints(?string $value): void
    {
        $this->validator->validate($value, new DatabaseIdRange());

        $this->assertNoViolation();
    }

    public function testANumberAboveTheRangeIsInvalid(): void
    {
        $this->validator->validate('2147483648', new DatabaseIdRange());

        $this->buildViolation('This value is not a valid id.')->assertRaised();
    }

    public function testAnotherConstraintIsRefused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('1', new NotNull());
    }

    #[\Override]
    protected function createValidator(): DatabaseIdRangeValidator
    {
        return new DatabaseIdRangeValidator();
    }
}
