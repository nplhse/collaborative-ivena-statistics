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
    public const string PLUGIN_REMOVED = 'plugin_removed';

    /**
     * @param array<string, string> $parameters of the message
     */
    private function __construct(
        public readonly string $reason,
        private readonly array $parameters = [],
    ) {
        parent::__construct(\sprintf('The removal of the hospital data cannot start: %s.', $reason));
    }

    public static function alreadyRunning(): self
    {
        return new self(self::ALREADY_RUNNING);
    }

    /**
     * @param list<string> $namespaces migration namespaces of the removed plugins
     */
    public static function pluginRemoved(array $namespaces): self
    {
        return new self(self::PLUGIN_REMOVED, ['plugins' => implode(', ', $namespaces)]);
    }

    public function message(): TranslatableMessage
    {
        return new TranslatableMessage('hospital_data_removal.refused.'.$this->reason, $this->parameters, 'allocation');
    }
}
