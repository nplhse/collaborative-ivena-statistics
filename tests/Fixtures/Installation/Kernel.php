<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Installation;

/**
 * An installation as in ADR 061: the kernel extends that of the application, and Symfony finds the project directory by
 * the composer.json next to it. Only the cache goes to var/ of the repository.
 */
final class Kernel extends \App\Kernel
{
    #[\Override]
    public function getCacheDir(): string
    {
        return \dirname(__DIR__, 3).'/var/cache/'.$this->environment.'_installation';
    }

    #[\Override]
    public function getLogDir(): string
    {
        return \dirname(__DIR__, 3).'/var/log';
    }
}
