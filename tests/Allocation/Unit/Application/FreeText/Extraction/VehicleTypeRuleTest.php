<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Unit\Application\FreeText\Extraction;

use App\Allocation\Application\FreeText\Extraction\CallSignForm;
use App\Allocation\Application\FreeText\Extraction\CallSignOccurrence;
use App\Allocation\Application\FreeText\Extraction\VehicleTypeRule;
use App\Allocation\Domain\Enum\VehiclePrefix;
use App\Allocation\Domain\Enum\VehicleType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VehicleTypeRuleTest extends TestCase
{
    #[DataProvider('occurrences')]
    public function testProposesType(string $callSign, CallSignForm $form, ?VehiclePrefix $prefix, VehicleType $expected): void
    {
        $occurrence = new CallSignOccurrence(null, $callSign, $form, $prefix, 0);

        self::assertSame($expected, VehicleTypeRule::propose($occurrence));
    }

    /**
     * @return iterable<string, array{string, CallSignForm, ?VehiclePrefix, VehicleType}>
     */
    public static function occurrences(): iterable
    {
        yield '82 is NEF' => ['3-82-1', CallSignForm::FULL, null, VehicleType::NEF];
        yield '83 is RTW' => ['3-83-1', CallSignForm::FULL, null, VehicleType::RTW];
        yield '84 is RTW' => ['3-84-1', CallSignForm::FULL, null, VehicleType::RTW];
        yield '85 is KTW' => ['3-85-1', CallSignForm::FULL, null, VehicleType::KTW];
        yield '91 is KTW' => ['3-91-1', CallSignForm::FULL, null, VehicleType::KTW];
        yield '93 is KTW' => ['3-93-1', CallSignForm::FULL, null, VehicleType::KTW];
        yield '87 is not decided' => ['3-87-1', CallSignForm::FULL, null, VehicleType::UNKNOWN];
        yield 'short form uses the middle group' => ['3-83', CallSignForm::SHORT, null, VehicleType::RTW];
        yield 'compact form has no middle group' => ['382', CallSignForm::COMPACT, null, VehicleType::UNKNOWN];
        yield 'written prefix wins' => ['3-83-1', CallSignForm::FULL, VehiclePrefix::NEF, VehicleType::NEF];
        yield 'written prefix on compact form' => ['382', CallSignForm::COMPACT, VehiclePrefix::RTW, VehicleType::RTW];
        yield 'NKTW is KTW' => ['4-83-1', CallSignForm::FULL, VehiclePrefix::NKTW, VehicleType::KTW];
        yield 'Florian names no type' => ['3-82-1', CallSignForm::FULL, VehiclePrefix::FLORIAN, VehicleType::NEF];
    }
}
