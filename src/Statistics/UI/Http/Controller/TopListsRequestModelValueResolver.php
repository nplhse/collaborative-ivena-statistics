<?php

declare(strict_types=1);

namespace App\Statistics\UI\Http\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class TopListsRequestModelValueResolver implements ValueResolverInterface
{
    public function __construct(
        private TopListsRequestModelFactory $requestModelFactory,
    ) {
    }

    /**
     * @return iterable<int, TopListsRequestModel>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (TopListsRequestModel::class !== $argument->getType()) {
            return;
        }

        yield $this->requestModelFactory->fromQuery($request->query, $request->attributes->getString('report'));
    }
}
