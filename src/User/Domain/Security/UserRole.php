<?php

declare(strict_types=1);

namespace App\User\Domain\Security;

final class UserRole
{
    public const string USER = 'ROLE_USER';

    public const string PARTICIPANT = 'ROLE_PARTICIPANT';

    public const string BOARD_MEMBER = 'ROLE_BOARD_MEMBER';

    public const string ADMIN = 'ROLE_ADMIN';

    public const string REVIEW_INDICATIONS = 'ROLE_REVIEW_INDICATIONS';

    /**
     * Participation in the encounter data pilot (ADR 028): pilot pages and navigation only, no case access.
     * Inherited by ROLE_ADMIN.
     */
    public const string ENCOUNTER_BETA = 'ROLE_ENCOUNTER_BETA';

    /** Every role of the application, in the order of the user form. Plugins declare their own roles (#2887). */
    public const array ALL = [
        self::ADMIN,
        self::PARTICIPANT,
        self::BOARD_MEMBER,
        self::USER,
        self::REVIEW_INDICATIONS,
        self::ENCOUNTER_BETA,
    ];

    public static function containsParticipant(mixed $roles): bool
    {
        if (!\is_array($roles)) {
            return false;
        }

        return array_any($roles, fn ($role): bool => self::PARTICIPANT === $role);
    }
}
