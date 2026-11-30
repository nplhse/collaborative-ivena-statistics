<?php

declare(strict_types=1);

namespace App\Tests\Shared\Unit\Infrastructure\Pagination;

use App\Shared\Infrastructure\Pagination\ResultCount;
use PHPUnit\Framework\TestCase;

final class ResultCountTest extends TestCase
{
    public function testAResultCountCannotBeNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ResultCount::exact(-1);
    }
}
