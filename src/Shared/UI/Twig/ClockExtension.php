<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig;

use Psr\Clock\ClockInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The application clock in templates (ADR 021): `clock_now()` instead of `'now'|date`, which reads the system time
 * and ignores mockTime() in tests.
 */
final readonly class ClockExtension
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    #[AsTwigFunction('clock_now')]
    public function now(): \DateTimeImmutable
    {
        return $this->clock->now();
    }
}
