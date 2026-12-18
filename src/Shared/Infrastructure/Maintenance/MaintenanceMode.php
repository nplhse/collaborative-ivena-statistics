<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Maintenance;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Maintenance mode (#1680, ADR 046): on while the flag file exists. The file lies in a directory that Deployer shares
 * between releases, so the old and the new release see the same switch. Its modification time is "since".
 * The read-only mode (ADR 046, amendment of ADR 057) is a second file `read-only` in the same directory, only valid
 * together with the flag file: administrators can read but change nothing through the web interface.
 */
final readonly class MaintenanceMode
{
    /** How long visitors and monitors are asked to wait before they try again. */
    public const int RETRY_AFTER_SECONDS = 300;

    /** @psalm-suppress PossiblyUnusedMethod Symfony autowires this service */
    public function __construct(
        #[Autowire(param: 'app.maintenance_flag_file')]
        private string $flagFile,
    ) {
    }

    public function isEnabled(): bool
    {
        clearstatcache(true, $this->flagFile);

        return is_file($this->flagFile);
    }

    public function isReadOnly(): bool
    {
        clearstatcache(true, $this->readOnlyFile());

        return $this->isEnabled() && is_file($this->readOnlyFile());
    }

    public function enabledSince(): ?\DateTimeImmutable
    {
        if (!$this->isEnabled()) {
            return null;
        }

        $modified = filemtime($this->flagFile);

        return false === $modified ? null : new \DateTimeImmutable('@'.$modified);
    }

    /**
     * Switches the normal maintenance mode on, also from the read-only mode. Keeps the time of an earlier switch-on,
     * so "since" stays the start of the maintenance.
     */
    public function enable(): void
    {
        new Filesystem()->remove($this->readOnlyFile());
        if (!$this->isEnabled()) {
            new Filesystem()->dumpFile($this->flagFile, '');
        }
    }

    /** Switches the read-only mode on, also from the normal maintenance mode; "since" stays as in enable(). */
    public function enableReadOnly(): void
    {
        if (!$this->isEnabled()) {
            new Filesystem()->dumpFile($this->flagFile, '');
        }
        new Filesystem()->dumpFile($this->readOnlyFile(), '');
    }

    public function disable(): void
    {
        new Filesystem()->remove([$this->readOnlyFile(), $this->flagFile]);
    }

    private function readOnlyFile(): string
    {
        return \dirname($this->flagFile).'/read-only';
    }
}
