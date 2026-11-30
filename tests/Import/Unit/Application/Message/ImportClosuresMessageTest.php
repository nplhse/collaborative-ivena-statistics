<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Message;

use App\Import\Application\Message\ImportClosuresMessage;
use App\Import\Domain\Enum\ImportType;
use PHPUnit\Framework\TestCase;

/**
 * The message names its import type, so a run whose retries are exhausted keeps the job of its normal attempts (ADR 018, #1070).
 */
final class ImportClosuresMessageTest extends TestCase
{
    public function testNamesTheImportTypeItProcesses(): void
    {
        $message = new ImportClosuresMessage(1, 'run');

        $type = $message->getImportType();

        self::assertSame(ImportType::CLOSURE, $type);
    }
}
