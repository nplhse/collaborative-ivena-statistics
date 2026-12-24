<?php

declare(strict_types=1);

namespace App\Shared\Domain\Validation\Constraints;

use App\Shared\Domain\DatabaseId;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class DatabaseIdRangeValidator extends ConstraintValidator
{
    #[\Override]
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof DatabaseIdRange) {
            throw new UnexpectedTypeException($constraint, DatabaseIdRange::class);
        }

        if (DatabaseId::exceedsRange($value)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
