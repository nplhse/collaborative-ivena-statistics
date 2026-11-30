<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\Mapping;

use App\Import\Application\Exception\ImportException;
use App\Import\Application\Mapping\ClosureFacilityKindCatalog;
use PHPUnit\Framework\TestCase;

final class ClosureFacilityKindCatalogTest extends TestCase
{
    public function testUnknownFacilityKindIsRejected(): void
    {
        $catalog = new ClosureFacilityKindCatalog();

        $this->expectException(ImportException::class);

        $catalog->resolve('Praxis');
    }
}
