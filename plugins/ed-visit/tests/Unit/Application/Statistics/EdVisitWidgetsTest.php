<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Application\Statistics;

use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Statistics\EdVisitWidgets;
use PHPUnit\Framework\TestCase;

final class EdVisitWidgetsTest extends TestCase
{
    public function testTheIndicatorsAreThoseOfTheShippedCatalog(): void
    {
        $catalog = json_decode((string) file_get_contents(\dirname(__DIR__, 4).'/src/Application/Catalog/mts-de.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertIsArray($catalog);
        self::assertEquals(array_combine(array_map(MtsCatalog::code(...), $catalog['indicators']), $catalog['indicators']), EdVisitWidgets::MTS_INDICATORS);
    }
}
