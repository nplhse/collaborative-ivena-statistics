<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Application\Statistics;

use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitFactSources;
use PHPUnit\Framework\TestCase;

final class EdVisitFactSourcesTest extends TestCase
{
    public function testTheDiagramsAreThoseOfTheShippedCatalog(): void
    {
        $catalog = json_decode((string) file_get_contents(\dirname(__DIR__, 4).'/src/Application/Catalog/mts-de.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($catalog);
        self::assertEqualsCanonicalizing(array_map(MtsCatalog::code(...), $catalog['diagrams']), EdVisitFactSources::MTS_DIAGRAMS);
    }
}
