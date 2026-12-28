<?php

declare(strict_types=1);

namespace App\Plugin\Application;

/**
 * The key a registered plugin bundle declares, the Composer package the bundle belongs to, and the package recorded
 * for the key (ADR 059, "Plugin keys are permanent and unique"). A bundle outside every installed package belongs to
 * the application package, as the test bundle does.
 */
final readonly class PluginKey
{
    /**
     * @param string|null $recordedPackage the package recorded for the key; null when the key is not recorded yet
     */
    public function __construct(
        public string $key,
        public string $package,
        public ?string $recordedPackage,
    ) {
    }

    /**
     * @psalm-assert-if-true string $this->recordedPackage
     *
     * @phpstan-assert-if-true string $this->recordedPackage
     */
    public function isTakenByAnotherPackage(): bool
    {
        return null !== $this->recordedPackage && $this->recordedPackage !== $this->package;
    }
}
