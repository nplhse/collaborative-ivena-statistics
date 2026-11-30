<?php

declare(strict_types=1);

namespace App\Tests\Shared\Doubles;

/**
 * A value object that only offers its string form, for code that accepts any \Stringable.
 */
final readonly class StringableValue implements \Stringable
{
    public function __construct(private string $value)
    {
    }

    #[\Override]
    public function __toString(): string
    {
        return $this->value;
    }
}
