<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\PersonalData;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\PersonalData\PersonalDataCatalog;
use Doctrine\DBAL\Connection;

/**
 * The personal data overview lists every place that stores data of an account (#1576, ADR 052). A new column of
 * `user` fails here until it is added to PersonalDataCatalog and to docs/04-features/user/personal-data-inventory.md;
 * a removed one fails until it leaves the list. New foreign keys to `user` are checked by PersonalDataReferenceCheck
 * in `app:plugin:status --strict` (#2893); those of a plugin table belong in the plugin's dataTables() (#2888).
 */
final class PersonalDataCatalogTest extends DatabaseKernelTestCase
{
    public function testEveryColumnOfTheAccountIsListed(): void
    {
        /** @var list<string> $columns */
        $columns = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = 'user' ORDER BY column_name",
        );
        $listed = array_keys(PersonalDataCatalog::ACCOUNT_COLUMNS);
        sort($listed);

        self::assertSame($columns, $listed, 'Add the column to PersonalDataCatalog::ACCOUNT_COLUMNS and the personal data inventory.');
    }

    public function testEveryKindAndCategoryIsShown(): void
    {
        self::assertSame([], array_values(array_diff(array_unique(array_values(PersonalDataCatalog::REFERENCES)), array_keys(PersonalDataCatalog::TYPES))));
        self::assertSame([], array_values(array_diff([...array_values(PersonalDataCatalog::ACCOUNT_COLUMNS), ...array_values(PersonalDataCatalog::TYPES)], array_keys(PersonalDataCatalog::CATEGORIES))));
    }
}
