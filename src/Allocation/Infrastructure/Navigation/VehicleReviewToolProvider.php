<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Navigation;

use App\Allocation\Application\Security\VehicleReviewAttribute;
use App\Shared\Application\Navigation\Tool\Tool;
use App\Shared\Application\Navigation\Tool\ToolCategory;
use App\Shared\Application\Navigation\Tool\ToolProviderInterface;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Lists the vehicle review (ADR 054) in the Tools section (ADR 031), for administrators and hospital owners.
 *
 * @psalm-suppress UnusedClass Tagged via ToolProviderInterface.
 */
final readonly class VehicleReviewToolProvider implements ToolProviderInterface
{
    public const string KEY = 'vehicle_review';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function tools(): array
    {
        if (!$this->authorizationChecker->isGranted(VehicleReviewAttribute::VIEW)) {
            return [];
        }

        return [
            new Tool(
                key: self::KEY,
                titleKey: 'tools.vehicle_review.title',
                descriptionKey: 'tools.vehicle_review.description',
                translationDomain: 'allocation',
                route: 'app_tools_vehicle_review',
                icon: 'tabler:ambulance',
                category: ToolCategory::Matching,
                topics: [ToolTopic::Allocations],
            ),
        ];
    }
}
