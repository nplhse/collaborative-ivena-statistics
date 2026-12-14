<?php

declare(strict_types=1);

namespace App\Tests\Shared\Doubles;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * Ignores the route name and returns `/explore/state` with the parameters as query string, so a test can read
 * which parameters a URL keeps or drops.
 */
final class FixedPathUrlGenerator implements UrlGeneratorInterface
{
    /**
     * @param array<array-key, mixed> $parameters
     */
    #[\Override]
    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        $query = http_build_query($parameters);

        return '/explore/state'.('' === $query ? '' : '?'.$query);
    }

    #[\Override]
    public function setContext(RequestContext $context): void
    {
    }

    #[\Override]
    public function getContext(): RequestContext
    {
        return new RequestContext();
    }
}
