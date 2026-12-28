<?php

declare(strict_types=1);

namespace App\User\Application\PersonalData;

/**
 * One category of the personal data overview (#1576): the values worth showing, and how many records of each kind
 * refer to the account in this category. Secrets (password hash, two-factor secret, backup codes) are never values.
 */
final readonly class PersonalDataCategory
{
    /**
     * @param array<string, scalar|\DateTimeImmutable|list<string>|list<array<string, scalar|null>>|null> $values
     * @param array<string, int>                                                                          $records       kind of record (PersonalDataCatalog::TYPES) => number, only kinds with records
     * @param array<string, array<string, int>>                                                           $pluginRecords plugin key => the part of these numbers from its tables
     */
    public function __construct(
        public string $key,
        public PersonalDataTreatment $treatment,
        public array $values,
        public array $records,
        public array $pluginRecords = [],
    ) {
    }

    /**
     * @return array<string, int> the records without those of plugins, only kinds with records
     */
    public function applicationRecords(): array
    {
        $records = $this->records;
        foreach ($this->pluginRecords as $pluginRecords) {
            foreach ($pluginRecords as $type => $count) {
                $records[$type] -= $count;
            }
        }

        return array_filter($records);
    }
}
