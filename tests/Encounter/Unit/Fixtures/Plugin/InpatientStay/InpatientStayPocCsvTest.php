<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Fixtures\Plugin\InpatientStay;

use App\Tests\Support\Encounter\Poc\InpatientStayPoc;
use PHPUnit\Framework\TestCase;

/**
 * The checked-in stay file of the test bundle (used by the acceptance story and the browser check) is the file
 * InpatientStayPoc builds, so both describe the same four rows.
 */
final class InpatientStayPocCsvTest extends TestCase
{
    public function testTheCheckedInCsvMatchesTheProofData(): void
    {
        self::assertStringEqualsFile(\dirname(__DIR__, 6).'/'.InpatientStayPoc::CSV, InpatientStayPoc::stays());
    }
}
