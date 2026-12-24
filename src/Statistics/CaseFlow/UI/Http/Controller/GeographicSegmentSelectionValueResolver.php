<?php

declare(strict_types=1);

namespace App\Statistics\CaseFlow\UI\Http\Controller;

use App\Statistics\Application\StatisticsQueryKeys;
use App\Statistics\Application\StatisticsQueryValue;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegment;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentProfileDimension;
use App\Statistics\CaseFlow\Application\GeographicSegment\GeographicSegmentSelection;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final readonly class GeographicSegmentSelectionValueResolver implements ValueResolverInterface
{
    /**
     * @return iterable<int, GeographicSegmentSelection>
     */
    #[\Override]
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        if (GeographicSegmentSelection::class !== $argument->getType()) {
            return;
        }

        yield new GeographicSegmentSelection(
            GeographicSegment::tryFromQueryValue(StatisticsQueryValue::text($request->query, StatisticsQueryKeys::GEO_SEGMENT)),
            GeographicSegmentProfileDimension::fromQueryValue(
                StatisticsQueryValue::text($request->query, StatisticsQueryKeys::GEO_PROFILE),
            ),
        );
    }
}
