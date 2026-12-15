<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Monitoring\Sentry;

use Symfony\Contracts\Service\ResetInterface;

/**
 * The path of the current request with its route parameters as placeholders (#2509), for example
 * `/reset-password/reset/{token}` instead of the token itself. SentryRequestContextSubscriber records it after
 * routing; SentryEventScrubber replaces the path of URLs that point to this request. It is kept here because a
 * transaction is sent after the response, when the request is no longer on the request stack.
 *
 * A path without a route (404, an error before routing) is kept as it is: it names what was requested. Reset between
 * requests and messages.
 */
final class SentryRequestPath implements ResetInterface
{
    private ?string $path = null;

    private ?string $template = null;

    /**
     * @param string               $path        the raw path of the request, base URL included
     * @param array<string, mixed> $routeParams the `_route_params` of the request
     */
    public function record(string $path, array $routeParams): void
    {
        $values = [];
        foreach ($routeParams as $name => $value) {
            if ((\is_string($value) || \is_int($value)) && '' !== (string) $value) {
                $values[(string) $value] ??= '{'.$name.'}';
            }
        }

        $segments = array_map(
            static fn (string $segment): string => $values[rawurldecode($segment)] ?? $segment,
            explode('/', $path),
        );

        $this->path = $path;
        $this->template = implode('/', $segments);
    }

    /**
     * The URL with the path of the current request replaced by its template; other URLs stay as they are.
     */
    public function template(string $url): string
    {
        if (null === $this->path || null === $this->template) {
            return $url;
        }

        $path = parse_url($url, \PHP_URL_PATH);
        if ($path !== $this->path) {
            return $url;
        }

        $start = strpos($url, '://');
        $offset = false === $start ? 0 : (int) strpos($url, '/', $start + 3);

        return substr($url, 0, $offset).$this->template;
    }

    #[\Override]
    public function reset(): void
    {
        $this->path = null;
        $this->template = null;
    }
}
