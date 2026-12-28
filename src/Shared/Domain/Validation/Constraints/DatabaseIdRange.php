<?php

declare(strict_types=1);

namespace App\Shared\Domain\Validation\Constraints;

use Symfony\Component\Validator\Constraint;

/**
 * For every query parameter that holds an id: a number above DatabaseId::MAX is invalid. Other values, such as `none`,
 * are left to the other constraints of the property.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class DatabaseIdRange extends Constraint
{
    public string $message = 'This value is not a valid id.';
}
