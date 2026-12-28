<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Infrastructure\PersonalData;

use App\User\Infrastructure\PersonalData\PersonalDataReferenceCheck;
use PHPUnit\Framework\TestCase;

final class PersonalDataReferenceCheckTest extends TestCase
{
    public function testAnUnlistedForeignKeyOfAMappedTableIsAProblem(): void
    {
        $problems = PersonalDataReferenceCheck::unlisted(
            ['acme_note.author_id', 'audit_log.user_id', 'old_plugin_note.author_id'],
            ['acme_note', 'audit_log'],
            ['audit_log.user_id'],
        );

        self::assertSame(['The column acme_note.author_id refers to user accounts, but no personal data reference lists it.'], $problems);
    }

    public function testTablesWithoutMappedEntityAreLeftToTheTableList(): void
    {
        // The table of a removed plugin stays without code; #2888 covers it.
        self::assertSame([], PersonalDataReferenceCheck::unlisted(['old_plugin_note.author_id'], ['audit_log'], []));
    }
}
