<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use App\Statistics\Application\DTO\StatisticsDrawerFilter;
use App\Statistics\Application\StatisticsDrawerFilterFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

/**
 * For pages that offer the whole drawer. A page that hides drawer fields uses the factory, because it has to name them.
 */
final readonly class StatisticsDrawerFilterValueResolver implements ValueResolverInterface
{
    public function __construct(
        private StatisticsDrawerFilterFactory $drawerFilterFactory,
    ) {
    }

    /**
     * @return iterable<int, StatisticsDrawerFilter>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (StatisticsDrawerFilter::class !== $argument->getType()) {
            return;
        }

        yield $this->drawerFilterFactory->fromRequest($request);
    }
}
