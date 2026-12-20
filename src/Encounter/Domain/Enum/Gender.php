<?php

declare(strict_types=1);

namespace App\Encounter\Domain\Enum;

/**
 * `gender` of the `ed_visit` exchange format (#1047).
 */
enum Gender: string
{
    case Male = 'M';
    case Female = 'F';
    case Diverse = 'X';
}
