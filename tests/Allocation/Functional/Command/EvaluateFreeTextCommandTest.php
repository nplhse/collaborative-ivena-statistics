<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Functional\Command;

use App\Tests\Support\Allocation\FreeTextAllocationFixture;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class EvaluateFreeTextCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use FreeTextAllocationFixture;

    /**
     * Invented notes with made-up words that occur nowhere in the command's own texts. None of them, and none
     * of their distinctive parts, may appear in any output.
     */
    private const array NOTES = [
        'Herr Quaxelmann, Rückruf 0170 9876543',
        'RTW 7-84-3 Zebrafant',
        'Florian Wolkenbach 7/84/2 Schockraum',
        'Kribbelweg 17, 65432 Plunderhausen',
        'geb. 29.02.1944 Murkelinde',
    ];

    private const array DISTINCTIVE_PARTS = [
        'Quaxelmann', '9876543', '0170', '7-84-3', 'Zebrafant', 'Wolkenbach', '7/84/2', 'Kribbelweg', '65432',
        'Plunderhausen', '29.02.1944', 'Murkelinde',
    ];

    public function testPrintsNoFreeTextInTableOrJson(): void
    {
        $tester = $this->testerWithNotes();

        foreach ([[], ['--by' => 'hospital'], ['--by' => 'month', '--min-cell' => '1'], ['--format' => 'json'], ['--format' => 'json', '--by' => 'hospital', '--min-cell' => '1']] as $options) {
            self::assertSame(Command::SUCCESS, $tester->execute($options));
            $display = $tester->getDisplay();
            foreach ([...self::NOTES, ...self::DISTINCTIVE_PARTS] as $text) {
                self::assertStringNotContainsStringIgnoringCase($text, $display, 'Options: '.json_encode($options));
            }
        }
    }

    /**
     * Fixture: 5 filled notes of one hospital in May 2026. Over all hospitals without breakdown the counts are exact
     * (5 filled, 2 call signs, middle group 84); by hospital every count below 10 is suppressed, with --min-cell=1
     * it is shown again. The middle-group cross table is suppressed in every scope.
     */
    public function testSuppressesSmallCellsInBreakdownsOnly(): void
    {
        $tester = $this->testerWithNotes();

        $tester->execute(['--format' => 'json']);
        $total = $this->json($tester);
        self::assertSame(5, $total['fill']['total']['filled']);
        self::assertSame(100.0, $total['fill']['total']['filled_share']);
        self::assertSame(2, $total['call_signs']['total']['occurrences']);
        self::assertSame(84, $total['middle_groups'][0]['middle_group']);
        self::assertNull($total['middle_groups'][0]['total']);
        self::assertSame(1, $total['patterns']['total']['name_indicator']['rows']);

        $tester->execute(['--format' => 'json', '--by' => 'hospital']);
        $byHospital = $this->json($tester);
        $hospitalCells = array_values($byHospital['fill'])[0];
        self::assertNull($hospitalCells['filled']);
        self::assertNull($hospitalCells['filled_share']);
        self::assertGreaterThan(0, $byHospital['suppressed_cells']);

        $tester->execute(['--format' => 'json', '--by' => 'hospital', '--min-cell' => '1']);
        $exact = $this->json($tester);
        self::assertSame(5, array_values($exact['fill'])[0]['filled']);
        self::assertSame(2, $exact['middle_groups'][0]['total']);
        self::assertSame(0, $exact['suppressed_cells']);

        $tester->execute(['--by' => 'hospital']);
        self::assertStringContainsString('< 10', $tester->getDisplay());
    }

    public function testLimitsThePeriod(): void
    {
        $tester = $this->testerWithNotes();

        $tester->execute(['--format' => 'json', '--from' => '2026-06-01', '--to' => '2026-06-30']);

        self::assertSame([], $this->json($tester)['fill']);
    }

    public function testRejectsInvalidOptions(): void
    {
        self::bootKernel();
        $tester = $this->tester();

        foreach ([['--by' => 'week'], ['--format' => 'csv'], ['--min-cell' => '0'], ['--hospital' => ['abc']], ['--to' => '2026-05-01'], ['--from' => '2026-13-01']] as $options) {
            self::assertSame(Command::INVALID, $tester->execute($options), json_encode($options) ?: '');
        }
    }

    private function testerWithNotes(): CommandTester
    {
        self::bootKernel();
        self::mockTime('2026-12-09 10:00:00');
        $this->createFreeTextBase();
        foreach (self::NOTES as $notes) {
            $this->allocationWithNotes($notes);
        }

        return $this->tester();
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::$kernel ?? self::bootKernel());

        return new CommandTester($application->find('app:allocation:evaluate-free-text'));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(CommandTester $tester): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($tester->getDisplay(), true, flags: \JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
