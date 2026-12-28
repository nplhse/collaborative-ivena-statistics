<?php

declare(strict_types=1);

namespace App\Encounter\Domain\Enum;

/**
 * `gender` of an encounter in the exchange format (#1047, #2934).
 */
enum Gender: string
{
    case Male = 'M';
    case Female = 'F';
    case Diverse = 'X';
}
