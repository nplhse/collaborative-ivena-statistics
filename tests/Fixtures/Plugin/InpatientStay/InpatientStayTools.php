<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Shared\Application\Navigation\Tool\Tool;
use App\Shared\Application\Navigation\Tool\ToolCategory;
use App\Shared\Application\Navigation\Tool\ToolProviderInterface;
use App\Shared\Application\Navigation\Tool\ToolTopic;
use App\Tests\Fixtures\Plugin\InpatientStay\Controller\ListInpatientStaysController;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class InpatientStayTools implements ToolProviderInterface
{
    public const string KEY = 'inpatient_stay_test';

    public function __construct(
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    #[\Override]
    public function tools(): array
    {
        if (!$this->authorizationChecker->isGranted(InpatientStayUiAccess::ROLE)) {
            return [];
        }

        return [new Tool(
            key: self::KEY,
            titleKey: 'inpatient_stay_test.tool.title',
            descriptionKey: 'inpatient_stay_test.tool.description',
            translationDomain: 'inpatient_stay_test',
            route: ListInpatientStaysController::ROUTE,
            icon: 'tabler:bed',
            category: ToolCategory::DataPreparation,
            topics: [ToolTopic::Encounters],
        )];
    }
}
