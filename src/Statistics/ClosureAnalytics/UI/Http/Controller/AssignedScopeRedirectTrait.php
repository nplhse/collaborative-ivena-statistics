<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\User\Domain\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For controllers with a ClosureAnalyticsScopeRedirector $scopeRedirector.
 */
trait AssignedScopeRedirectTrait
{
    /**
     * @param array<string, mixed> $routeParams
     */
    private function redirectAssignedScope(
        Request $request,
        ?User $user,
        string $route,
        array $routeParams = [],
    ): ?Response {
        $query = $this->scopeRedirector->canonicalRedirectQuery($request->query->all(), $user);
        if (null === $query) {
            return null;
        }

        return $this->redirectToRoute($route, [...$routeParams, ...$query]);
    }
}
