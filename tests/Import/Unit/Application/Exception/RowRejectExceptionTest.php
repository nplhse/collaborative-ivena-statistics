<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Exception;

use App\Import\Application\Exception\RowRejectException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RowRejectExceptionTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function contexts(): iterable
    {
        yield 'error code of an ImportException' => [['error_code' => 'REF_NOT_FOUND', 'field' => 'department'], 'ref_not_found'];
        yield 'validator reject without code' => [[], 'validation'];
        yield 'code with a value in it' => [['error_code' => 'REF_NOT_FOUND: Kardiologie'], 'validation'];
        yield 'code that is no string' => [['error_code' => 17], 'validation'];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('contexts')]
    public function testTheReasonCategoryIsTheErrorCodeOrValidation(array $context, string $expected): void
    {
        self::assertSame($expected, new RowRejectException(['age: invalid'], $context)->reasonCategory());
    }
}
