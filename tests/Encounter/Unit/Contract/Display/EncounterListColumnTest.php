<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Contract\Display;

use App\Encounter\Contract\Display\EncounterListColumn;
use PHPUnit\Framework\TestCase;

/**
 * Key format of an encounter list column.
 */
final class EncounterListColumnTest extends TestCase
{
    public function testColumnKeysMustBeSimple(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EncounterListColumn('Triage-Category', 'label', 'encounter');
    }
}
