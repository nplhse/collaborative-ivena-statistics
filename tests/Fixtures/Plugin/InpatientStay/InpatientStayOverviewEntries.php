<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Allocation\Application\Explore\Overview\ExploreEntry;
use App\Allocation\Application\Explore\Overview\ExploreEntryProviderInterface;
use App\Allocation\Application\Explore\Overview\ExploreGroup;
use App\Tests\Fixtures\Plugin\InpatientStay\Controller\InpatientStayStatisticsController;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * A tile of its own on the Explore overview; the schema tile comes through the encounter contract
 * (InpatientStayExploreEntries).
 */
final readonly class InpatientStayOverviewEntries implements ExploreEntryProviderInterface
{
    public const string KEY = 'inpatient-stay-statistics';

    #[\Override]
    public function exploreEntries(): array
    {
        return [new ExploreEntry(
            key: self::KEY,
            group: ExploreGroup::Features,
            title: new TranslatableMessage('inpatient_stay_test.statistics.title', domain: 'inpatient_stay_test'),
            description: new TranslatableMessage('inpatient_stay_test.statistics.description', domain: 'inpatient_stay_test'),
            icon: 'tabler:chart-bar',
            route: InpatientStayStatisticsController::ROUTE,
            grantedAttribute: InpatientStayUiAccess::ROLE,
        )];
    }
}
