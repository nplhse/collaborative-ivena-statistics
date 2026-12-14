<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Query\FreeText;

use App\Allocation\Application\Contracts\FreeTextPatternReaderInterface;
use App\Allocation\Application\FreeText\FreeTextEvaluationScope;
use App\Allocation\Application\FreeText\FreeTextPatternCatalog;
use App\Allocation\Infrastructure\Query\FreeText\FreeTextPatternQuery;
use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class FreeTextPatternQueryTest extends KernelTestCase
{
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Fixture: one invented note per pattern, plus near misses ("nachts" is no NA, a call sign is no phone
     * number, a blank note is not counted). Expected: the number of notes per pattern listed below, each counted
     * once per note; 6 notes with at least one personal-data indicator.
     */
    public function testCountsNotesPerPatternCaseInsensitively(): void
    {
        self::bootKernel();
        $this->createFreeTextBase();
        foreach ([
            'NA nachgefordert',                 // emergency_physician
            'Notärztin an Bord',                // emergency_physician
            'nachts Name unbekannt',            // name_indicator only
            'Schockraum, Voranmeldung erfolgt', // resus_room, pre_alert
            '4MRGN isoliert',                   // isolation
            'RÜCKVERLEGUNG AUS KLINIK',         // transfer (upper-case umlaut)
            'Hubschrauber',                     // air_rescue
            'ITW angefordert',                  // intensive_transport
            'kein Bett frei',                   // bed_capacity
            'mit Begleitperson',                // accompanying_person
            'geb. 01.02.1950',                  // date, date_of_birth_keyword
            'Rückruf 0170 1234567',             // phone_number, phone_keyword
            'Musterstraße 12, 12345 Musterort', // street_address, postal_code
            'Frau M.',                          // name_indicator
            'kontakt@example.org',              // email_address
            'RTW 3-82-1',                       // no pattern
            '   ',                              // blank, not counted
        ] as $notes) {
            $this->allocationWithNotes($notes);
        }

        $result = $this->query()->fetch(new FreeTextEvaluationScope(), FreeTextPatternCatalog::patterns());

        self::assertSame([
            'emergency_physician' => 2,
            'air_rescue' => 1,
            'intensive_transport' => 1,
            'pre_alert' => 1,
            'resus_room' => 1,
            'isolation' => 1,
            'transfer' => 1,
            'bed_capacity' => 1,
            'accompanying_person' => 1,
            'date' => 1,
            'date_of_birth_keyword' => 1,
            'phone_number' => 1,
            'phone_keyword' => 1,
            'street_address' => 1,
            'postal_code' => 1,
            'name_indicator' => 2,
            'email_address' => 1,
            FreeTextPatternReaderInterface::ANY_PERSONAL_DATA => 6,
        ], $result['total']);
    }

    private function query(): FreeTextPatternQuery
    {
        return self::getContainer()->get(FreeTextPatternQuery::class);
    }
}
