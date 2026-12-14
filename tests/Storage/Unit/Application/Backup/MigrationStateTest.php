<?php

declare(strict_types=1);

namespace App\Tests\Storage\Unit\Application\Backup;

use App\Storage\Application\Backup\MigrationState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MigrationStateTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, list<string>, list<string>, list<string>, bool, bool}>
     */
    public static function migrationStates(): iterable
    {
        yield 'same migrations' => [['V1', 'V2'], ['V1', 'V2'], [], [], false, false];
        yield 'older backup' => [['V1'], ['V1', 'V2', 'V3'], ['V2', 'V3'], [], true, false];
        // A backup of another branch can be both: it misses V2 and holds V9 the code does not know.
        yield 'older and newer backup' => [['V1', 'V9'], ['V1', 'V2'], ['V2'], ['V9'], true, true];
    }

    /**
     * @param list<string> $executed
     * @param list<string> $available
     * @param list<string> $pending
     * @param list<string> $unknown
     */
    #[DataProvider('migrationStates')]
    public function testTellsAnOlderFromANewerBackup(array $executed, array $available, array $pending, array $unknown, bool $older, bool $newer): void
    {
        $state = MigrationState::compare($executed, $available);

        self::assertSame($pending, $state->pending);
        self::assertSame($unknown, $state->unknown);
        self::assertSame($older, $state->isOlder());
        self::assertSame($newer, $state->isNewer());
    }
}
