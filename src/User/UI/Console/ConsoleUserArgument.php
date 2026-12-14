<?php

declare(strict_types=1);

namespace App\User\UI\Console;

/**
 * The `<user>` argument of the user commands: the integer ID of the account (#953, decisions D10 and D13).
 */
final class ConsoleUserArgument
{
    public const string DESCRIPTION = 'ID of the user';

    /**
     * @return positive-int|null the ID, or null when the value is no positive integer
     */
    public static function id(string $value): ?int
    {
        $value = trim($value);
        if (!ctype_digit($value)) {
            return null;
        }

        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    public static function invalidMessage(string $value): string
    {
        return \sprintf('Expected the ID of a user, not "%s".', $value);
    }

    public static function unknownMessage(int $id): string
    {
        return \sprintf('No user found with ID %d.', $id);
    }
}
