<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

/**
 * One category of the personal data overview (#1576): the values worth showing, and how many records of the platform
 * refer to the account in this category. Secrets (password hash, two-factor secret, backup codes) are never values.
 */
final readonly class PersonalDataCategory
{
    /**
     * @param array<string, scalar|\DateTimeImmutable|list<string>|list<array<string, scalar|null>>|null> $values
     */
    public function __construct(
        public string $key,
        public PersonalDataTreatment $treatment,
        public array $values,
        public int $records,
    ) {
    }
}
