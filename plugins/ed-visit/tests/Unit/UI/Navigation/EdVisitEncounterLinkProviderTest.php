<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\UI\Navigation;

use Cois\Plugin\EdVisit\Application\Contract\VisitListReaderInterface;
use Cois\Plugin\EdVisit\UI\Navigation\EdVisitEncounterLinkProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The links from encounters to their ED visit pages, for core pages that list encounters such as the assignment
 * conflicts. The core reads the links in AssignmentConflictQueryTest with the test bundle's provider (#2714).
 */
final class EdVisitEncounterLinkProviderTest extends TestCase
{
    public function testEncountersWithAVisitLinkToItsPage(): void
    {
        $visits = self::createStub(VisitListReaderInterface::class);
        $visits->method('visitUids')->willReturn([7 => 'uid-7']);
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->expects(self::once())->method('generate')
            ->with('app_explore_ed_visit_show', ['visitUid' => 'uid-7'])
            ->willReturn('/explore/ed-visits/visit/uid-7');

        $links = new EdVisitEncounterLinkProvider($visits, $urlGenerator)->linksForEncounters([7, 8]);

        self::assertSame([7 => '/explore/ed-visits/visit/uid-7'], $links);
    }
}
