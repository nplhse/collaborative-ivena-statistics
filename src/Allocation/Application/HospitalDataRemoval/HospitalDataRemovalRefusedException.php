<?php

declare(strict_types=1);

namespace App\Allocation\Application\HospitalDataRemoval;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The removal of a hospital's data cannot be started now; nothing was changed.
 */
final class HospitalDataRemovalRefusedException extends \RuntimeException
{
    public const string ALREADY_RUNNING = 'already_running';

    private function __construct(
        public readonly string $reason,
    ) {
        parent::__construct(\sprintf('The removal of the hospital data cannot start: %s.', $reason));
    }

    public static function alreadyRunning(): self
    {
        return new self(self::ALREADY_RUNNING);
    }

    public function message(): TranslatableMessage
    {
        return new TranslatableMessage('hospital_data_removal.refused.'.$this->reason, domain: 'allocation');
    }
}
