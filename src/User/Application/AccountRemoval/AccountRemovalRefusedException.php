<?php

declare(strict_types=1);

namespace App\User\Application\AccountRemoval;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The account cannot be removed now (ADR 052, section 4). Nothing was changed.
 */
final class AccountRemovalRefusedException extends \RuntimeException
{
    public const string LAST_ADMINISTRATOR = 'last_administrator';

    public const string HOSPITAL_OWNER = 'hospital_owner';

    private function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf('The account cannot be removed: %s.', $reason));
    }

    public static function lastAdministrator(): self
    {
        return new self(self::LAST_ADMINISTRATOR);
    }

    public static function hospitalOwner(): self
    {
        return new self(self::HOSPITAL_OWNER);
    }

    public function message(): TranslatableMessage
    {
        return new TranslatableMessage('account_removal.refused.'.$this->reason, domain: 'user');
    }

    /**
     * The same reason addressed to the person who removes their own account (#1575).
     */
    public function selfMessage(): TranslatableMessage
    {
        return new TranslatableMessage('account_deletion.refused.'.$this->reason, domain: 'user');
    }
}
