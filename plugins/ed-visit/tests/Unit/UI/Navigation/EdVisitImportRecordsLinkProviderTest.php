<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\UI\Navigation;

use App\Encounter\Contract\Display\ImportRecordsLink;
use Cois\Plugin\EdVisit\UI\Navigation\EdVisitImportRecordsLinkProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The link from an ED visit import to its visits on the import detail page. Whether the page shows it (VIEW_CASES) is
 * tested in the core EncounterImportDetailPageTest with the test bundle's link (#2714).
 */
final class EdVisitImportRecordsLinkProviderTest extends TestCase
{
    public function testAnEdVisitImportLinksToItsVisits(): void
    {
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::once())->method('generate')
            ->with('app_explore_ed_visit_list', ['publicId' => 'hospital-uuid', 'importId' => 7])
            ->willReturn('/explore/ed-visits/hospital-uuid?importId=7');

        $link = new EdVisitImportRecordsLinkProvider($urlGenerator)->linkForImport('ed_visit', 7, 'hospital-uuid');

        self::assertInstanceOf(ImportRecordsLink::class, $link);
        self::assertSame('/explore/ed-visits/hospital-uuid?importId=7', $link->url);
        self::assertSame('tabler:stethoscope', $link->icon);
    }

    public function testImportsOfOtherSchemasGetNoLink(): void
    {
        self::assertNull(new EdVisitImportRecordsLinkProvider(self::createStub(UrlGeneratorInterface::class))->linkForImport('inpatient_stay', 7, 'hospital-uuid'));
    }
}
