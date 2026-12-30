<?php

declare(strict_types=1);

// The entries of the application. Their paths start at its directory, not at that of the installation.
return array_map(
    static fn (array $entry): array => str_starts_with($entry['path'] ?? '', './') ? ['path' => \dirname(__DIR__, 3).substr($entry['path'], 1)] + $entry : $entry,
    require __DIR__.'/../../../importmap.php',
);
