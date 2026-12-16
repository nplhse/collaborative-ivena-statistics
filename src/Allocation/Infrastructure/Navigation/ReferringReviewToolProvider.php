<?php

declare(strict_types=1);

namespace App\Allocation\Infrastructure\Navigation;

use App\Allocation\Application\Security\ReferringReviewAttribute;
use App\Shared\Application\Navigation\Tool\Tool;
use App\Shared\Application\Navigation\Tool\ToolCategory;
use App\Shared\Application\Navigation\Tool\ToolProviderInterface;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Lists the referring hospital review (ADR 054, section 7) in the Tools section (ADR 031), for administrators and
 * hospital owners.
 *
 * @psalm-suppress UnusedClass Tagged via ToolProviderInterface.
 */
final readonly class ReferringReviewToolProvider implements ToolProviderInterface
{
    public const string KEY = 'referring_review';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function tools(): array
    {
        if (!$this->authorizationChecker->isGranted(ReferringReviewAttribute::VIEW)) {
            return [];
        }

        return [
            new Tool(
                key: self::KEY,
                titleKey: 'tools.referring_review.title',
                descriptionKey: 'tools.referring_review.description',
                translationDomain: 'allocation',
                route: 'app_tools_referring_review',
                icon: 'tabler:building-hospital',
                category: ToolCategory::Matching,
                topics: [ToolTopic::Allocations],
            ),
        ];
    }
}
