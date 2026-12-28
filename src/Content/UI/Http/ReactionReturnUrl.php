<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

/**
 * Where a reaction form without JavaScript returns to (#1844): the page it was sent from, but only when that page is
 * on this site, so a foreign referer cannot turn the form into an open redirect.
 */
final class ReactionReturnUrl
{
    /**
     * @param string $schemeAndHttpHost of the current request, for example `https://example.org`
     *
     * @return string|null the referer, or null to go to the homepage
     *
     * @psalm-taint-escape redirect
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    public static function fromReferer(?string $referer, string $schemeAndHttpHost): ?string
    {
        return \is_string($referer) && str_starts_with($referer, $schemeAndHttpHost.'/') ? $referer : null;
    }
}
