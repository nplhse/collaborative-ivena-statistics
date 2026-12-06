<?php

declare(strict_types=1);

namespace App\Tests\PHPStan\Unit\Rules\Data;

use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\Option;

final class ConsoleDateInput
{
    #[Option]
    public ?\DateTimeImmutable $date = null;

    #[Argument]
    public \DateTimeInterface $day;

    #[Option]
    public ?string $from = null;

    public ?\DateTimeImmutable $notAnOption = null;

    public function __invoke(
        #[Option] ?\DateTime $until = null,
        #[Option] ?int $days = null,
        \DateTimeImmutable $notInput = new \DateTimeImmutable('2026-01-01'),
    ): int {
        return 0;
    }
}
