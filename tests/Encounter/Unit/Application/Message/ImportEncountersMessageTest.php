<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Message;

use App\Encounter\Application\Message\ImportEncountersMessage;
use App\Import\Domain\Enum\ImportType;
use PHPUnit\Framework\TestCase;

/**
 * The message names its import type, so a run whose retries are exhausted keeps the job of its normal attempts (ADR 018, #1070).
 */
final class ImportEncountersMessageTest extends TestCase
{
    public function testNamesTheImportTypeItProcesses(): void
    {
        $message = new ImportEncountersMessage(1, 'run');

        $type = $message->getImportType();

        self::assertSame(ImportType::ENCOUNTER, $type);
    }
}
