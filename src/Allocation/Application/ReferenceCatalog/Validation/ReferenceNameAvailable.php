<?php

declare(strict_types=1);

namespace App\Allocation\Application\ReferenceCatalog\Validation;

use Symfony\Component\Validator\Constraint;

/**
 * For the form of a department, speciality, assignment, occasion or infection, or of an alias of one: the import must resolve a spelling to
 * exactly one entry, so no alias repeats a name or another alias of the same type.
 */
final class ReferenceNameAvailable extends Constraint
{
    public string $isNameMessage = 'reference_name.is_name';

    public string $isAliasMessage = 'reference_name.is_alias';

    public string $variantMessage = 'reference_name.variant';
}
