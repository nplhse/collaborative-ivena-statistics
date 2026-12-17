<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Plugin\InpatientStay;

use App\Encounter\Contract\Display\ImportRecordsLink;
use App\Encounter\Contract\Display\ImportRecordsLinkProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * The link from a `test_visit` import to its records (#2714), so core tests cover the hook. The test bundle has no
 * page of its own for visits; the link opens its explore page with the import as filter.
 *
 * @psalm-suppress UnusedClass Tagged via ImportRecordsLinkProviderInterface.
 */
final readonly class TestVisitImportRecordsLink implements ImportRecordsLinkProviderInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    #[\Override]
    public function linkForImport(string $schema, int $importId, string $hospitalPublicId): ?ImportRecordsLink
    {
        if (TestVisitDimension::SCHEMA !== $schema) {
            return null;
        }

        return new ImportRecordsLink(
            new TranslatableMessage('inpatient_stay_test.test_visit.open_visits', domain: 'inpatient_stay_test'),
            $this->urlGenerator->generate('app_explore_inpatient_stays', ['importId' => $importId]),
            'tabler:list',
        );
    }
}
