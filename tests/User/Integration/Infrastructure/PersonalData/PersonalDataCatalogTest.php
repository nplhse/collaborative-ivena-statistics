<?php

declare(strict_types=1);

namespace App\Tests\User\Integration\Infrastructure\PersonalData;

use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Application\PersonalData\PersonalDataCatalog;
use App\User\Application\PersonalData\PersonalDataReferences;
use Doctrine\DBAL\Connection;

/**
 * The personal data overview lists every place that stores data of an account (#1576, ADR 052). A new column of
 * `user` or a new foreign key to `user` fails here until it is added to PersonalDataCatalog and to
 * docs/04-features/user/personal-data-inventory.md, or for a table of a plugin to the plugin's
 * PersonalDataReferenceProviderInterface and the plugin's docs (#2464); a removed one fails until it leaves the list.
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

    public function testEveryForeignKeyToTheAccountIsListed(): void
    {
        /** @var list<string> $references */
        $references = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT DISTINCT t.relname || '.' || a.attname
             FROM pg_constraint c
             JOIN pg_class t ON t.oid = c.conrelid
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.contype = 'f' AND c.confrelid = '\"user\"'::regclass
             ORDER BY 1",
        );
        $listed = array_keys(self::getContainer()->get(PersonalDataReferences::class)->all());
        sort($listed);

        self::assertSame($references, $listed, 'Add the reference to PersonalDataCatalog::REFERENCES and the personal data inventory, or to the PersonalDataReferenceProviderInterface of the plugin.');
    }

    public function testEveryKindAndCategoryIsShown(): void
    {
        self::assertSame([], array_values(array_diff(array_unique(array_values(PersonalDataCatalog::REFERENCES)), array_keys(PersonalDataCatalog::TYPES))));
        self::assertSame([], array_values(array_diff([...array_values(PersonalDataCatalog::ACCOUNT_COLUMNS), ...array_values(PersonalDataCatalog::TYPES)], array_keys(PersonalDataCatalog::CATEGORIES))));
    }
}
