<?php

declare(strict_types=1);

namespace App\Plugin\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

/**
 * A plugin key with the Composer package that declared it first (ADR 059, "Plugin keys are permanent and unique"),
 * and the last data table list of the plugin (#2888). The row stays when the plugin is removed: another package can
 * never take over the key and with it the permissions, statistics keys and saved analyses of the old plugin, and the
 * application still knows the plugin's tables without its code. Written by `app:plugin:status`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin')]
class RegisteredPlugin
{
    #[ORM\Id]
    #[ORM\Column(name: 'plugin_key', length: 32)]
    private string $key;

    #[ORM\Column(length: 255)]
    private string $package;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

    /**
     * @var list<array<string, mixed>> the normalized `dataTables()` of the plugin bundle (PluginDataTables::normalize())
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $dataTables = [];

    public function __construct(string $key, string $package)
    {
        $this->key = $key;
        $this->package = $package;
        $this->firstSeenAt = Clock::get()->now();
    }

    public function getKey(): string
    {
        return $this->key;
    }

    public function getPackage(): string
    {
        return $this->package;
    }

    public function getFirstSeenAt(): \DateTimeImmutable
    {
        return $this->firstSeenAt;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDataTables(): array
    {
        return $this->dataTables;
    }

    /**
     * @param list<array<string, mixed>> $dataTables
     *
     * @return bool whether the list changed
     */
    public function recordDataTables(array $dataTables): bool
    {
        if ($dataTables === $this->dataTables) {
            return false;
        }

        $this->dataTables = $dataTables;

        return true;
    }
}
