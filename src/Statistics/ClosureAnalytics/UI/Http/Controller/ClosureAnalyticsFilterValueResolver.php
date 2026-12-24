<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\UI\Http\Controller;

use App\Statistics\ClosureAnalytics\Application\DTO\ClosureAnalyticsFilter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class ClosureAnalyticsFilterValueResolver implements ValueResolverInterface
{
    /**
     * @return iterable<int, ClosureAnalyticsFilter>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (ClosureAnalyticsFilter::class !== $argument->getType()) {
            return;
        }

        yield ClosureAnalyticsFilterRequestResolver::fromRequest($request);
    }
}
