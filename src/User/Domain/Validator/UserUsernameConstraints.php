<?php

declare(strict_types=1);

namespace App\User\Domain\Validator;

use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

final class UserUsernameConstraints
{
    public const int MIN_LENGTH = 3;

    public const int MAX_LENGTH = 180;

    public const string PATTERN = '/^[\p{L}\p{N}._-]+$/u';

    /**
     * Digits only are reserved for internal IDs: administrators open objects by ID under the same
     * path as the profile (/explore/user/{id}, #1354).
     */
    public const string DIGITS_ONLY_PATTERN = '/^\d+$/';

    /** Reserved for removed accounts (`deleted-<id>`, ADR 052), so nobody can pose as one. */
    public const string RESERVED_PREFIX_PATTERN = '/^deleted-/i';

    /**
     * @return list<NotBlank|Length|Regex>
     */
    public static function forUsername(): array
    {
        return [
            new NotBlank(),
            new Length(min: self::MIN_LENGTH, max: self::MAX_LENGTH),
            new Regex(
                pattern: self::PATTERN,
                message: 'validation.username.format',
            ),
            new Regex(
                pattern: self::DIGITS_ONLY_PATTERN,
                message: 'validation.username.digits_only',
                match: false,
            ),
            new Regex(
                pattern: self::RESERVED_PREFIX_PATTERN,
                message: 'validation.username.reserved',
                match: false,
            ),
        ];
    }

    /**
     * Unicode-aware edge trim, matching Symfony form TrimListener / StringUtil::trim.
     */
    public static function trim(string $username): string
    {
        $trimmed = preg_replace('/^[\pZ\p{Cc}]+|[\pZ\p{Cc}]+$/u', '', $username);

        return $trimmed ?? $username;
    }
}
