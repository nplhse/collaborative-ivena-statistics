<?php

declare(strict_types=1);

namespace App\Plugin\Domain\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Clock\Clock;

/**
 * A plugin key with the Composer package that declared it first (ADR 059, "Plugin keys are permanent and unique").
 * The row stays when the plugin is removed, so that another package can never take over the key and with it the
 * permissions, statistics keys and saved analyses of the old plugin. Written by `app:plugin:status`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'plugin_key')]
class RegisteredPluginKey
{
    #[ORM\Id]
    #[ORM\Column(name: 'plugin_key', length: 32)]
    private string $key;

    #[ORM\Column(length: 255)]
    private string $package;

    #[ORM\Column]
    private \DateTimeImmutable $firstSeenAt;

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
}
