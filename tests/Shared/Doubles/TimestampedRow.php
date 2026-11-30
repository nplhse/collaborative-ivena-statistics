<?php

declare(strict_types=1);

namespace App\Tests\Shared\Doubles;

/**
 * An object row with public properties, for code that reads table cells from objects.
 */
final class TimestampedRow
{
    public function __construct(
        public ?\DateTimeImmutable $updatedAt,
        public \DateTimeImmutable $createdAt,
    ) {
    }
}
