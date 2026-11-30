<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Exception;

use App\Import\Application\Exception\ImportCreatorMissingException;
use PHPUnit\Framework\TestCase;

final class ImportCreatorMissingExceptionTest extends TestCase
{
    public function testMessageNamesTheImportWithoutCreator(): void
    {
        $exception = new ImportCreatorMissingException(42);

        $message = $exception->getMessage();

        self::assertSame('Import #42 has no createdBy user.', $message);
    }
}
