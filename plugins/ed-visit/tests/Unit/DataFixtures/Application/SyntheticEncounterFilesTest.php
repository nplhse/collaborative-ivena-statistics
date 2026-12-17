<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\DataFixtures\Application;

use App\DataFixtures\Generator\Infrastructure\Random\RandomStreams;
use App\Encounter\Contract\Schema\EncounterField;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Cois\Plugin\EdVisit\DataFixtures\Application\EdVisitExport;
use Cois\Plugin\EdVisit\DataFixtures\Application\EncounterShares;
use Cois\Plugin\EdVisit\DataFixtures\Application\GeneratedEncounters;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterExports;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterGenerator;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterKey;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticEncounterTruth;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisit;
use Cois\Plugin\EdVisit\DataFixtures\Application\SyntheticVisitKind;
use Cois\Plugin\EdVisit\Tests\Support\HandMadeAllocations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keys, exports and truth of synthetic encounter files (#1052), with five hand-made visits.
 */
final class SyntheticEncounterFilesTest extends TestCase
{
    private const string VECTORS = __DIR__.'/../../../../../../tests/Encounter/DataPrep/fixtures/fingerprint-vectors.json';

    public function testTheKeyCheckFollowsTheRuleOfTheTool(): void
    {
        $data = self::vectorFile();

        self::assertSame($data['keyCheck'], SyntheticEncounterKey::fromHex($data['key'])->checkValue());
    }

    #[DataProvider('fingerprintVectors')]
    public function testTheVisitFingerprintFollowsTheRuleOfTheTool(string $caseNumber, string $input, string $fingerprint): void
    {
        [, , $source, $anchor] = explode('|', $input);

        self::assertSame($fingerprint, SyntheticEncounterKey::fromHex(self::vectorFile()['key'])->visitFingerprint($caseNumber, $source, $anchor));
    }

    #[DataProvider('caseKeyVectors')]
    public function testTheCaseKeyFollowsTheRuleOfTheTool(string $caseNumber, string $caseKey): void
    {
        self::assertSame($caseKey, SyntheticEncounterKey::fromHex(self::vectorFile()['key'])->caseKey($caseNumber));
    }

    public function testATimestampWithMinutesGetsTheSeconds00(): void
    {
        $key = SyntheticEncounterKey::forHospital(740, 'a');

        self::assertSame(
            $key->visitFingerprint('42', 'admission', '2026-10-06T23:59:00'),
            $key->keysOf('42', ['ed_admission_at' => '2026-10-06T23:59', 'first_assessment_contact_at' => ''])['visit_fingerprint'],
        );
    }

    public function testAnAnchorThatIsNoTimestampIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        SyntheticEncounterKey::forHospital(740, 'a')->visitFingerprint('42', 'admission', '06.10.2026 23:59');
    }

    public function testTheKeyIsFixedPerSeedAndHospital(): void
    {
        self::assertSame(SyntheticEncounterKey::forHospital(740, 'a')->hex(), SyntheticEncounterKey::forHospital(740, 'a')->hex());
    }

    #[DataProvider('otherHospitalsAndSeeds')]
    public function testAnotherSeedOrHospitalGetsAnotherKey(int $seed, string $hospital): void
    {
        self::assertNotSame(SyntheticEncounterKey::forHospital(740, 'a')->hex(), SyntheticEncounterKey::forHospital($seed, $hospital)->hex());
    }

    public function testTheKeyFileIsReadableByTheTool(): void
    {
        $key = SyntheticEncounterKey::forHospital(740, 'a');

        self::assertSame(
            ['format' => 'encounter-key', 'version' => 1, 'label' => 'Test', 'created' => '2026-11-12', 'key' => $key->hex(), 'check' => $key->checkValue()],
            $key->keyFile('Test', '2026-11-12'),
        );
    }

    public function testOverlappingExportsRepeatDays11To20AndDocumentLateAssessmentsLater(): void
    {
        $generated = new GeneratedEncounters([
            $this->visit('1001', '2026-10-05T08:00'),
            $this->visit('1002', '2026-10-12T09:00'),
            $this->visit('1003', '2026-10-15T10:00', late: true),
            $this->visit('1004', '2026-10-20T23:50'),
            $this->visit('1005', '2026-10-28T11:00', late: true),
        ], []);

        [$first, $second] = SyntheticEncounterExports::overlapping($generated, new \DateTimeImmutable('2026-10-01'));

        self::assertSame('2026-10_part1', $first->name);
        self::assertSame(['1001', '1002', '1003', '1004'], $this->caseNumbers($first));
        self::assertSame(['1002', '1003', '1004', '1005'], $this->caseNumbers($second));
        // 1003 is first exported without assessment, then with it; 1005 appears for the first time in part 2.
        self::assertSame('', $first->rows[2]['cells']['first_assessment_contact_at']);
        self::assertSame('2026-10-15T10:07', $second->rows[1]['cells']['first_assessment_contact_at']);
        self::assertSame('', $second->rows[3]['cells']['first_assessment_contact_at']);
    }

    /**
     * With the hand-made allocations and 10 % late assessments, part 2 repeats visits of days 11–20 with and
     * without a late assessment, and every visit is in at least one part.
     */
    public function testOverlappingExportsOfGeneratedVisitsHoldEveryVisit(): void
    {
        $generated = new SyntheticEncounterGenerator(new RandomStreams())->generate(740, '0193f0a6-1111-7000-8000-000000000001', new \DateTimeImmutable('2026-10-01'), new \DateTimeImmutable('2026-10-31'), HandMadeAllocations::october2026(), new EncounterShares(lateAssessment: 0.10));

        [$first, $second] = SyntheticEncounterExports::overlapping($generated, new \DateTimeImmutable('2026-10-01'));

        $inFirst = array_fill_keys(array_map(spl_object_id(...), $first->visits()), true);
        $repeated = array_filter($second->visits(), static fn (SyntheticVisit $visit): bool => isset($inFirst[spl_object_id($visit)]));
        $refilled = array_filter($repeated, static fn (SyntheticVisit $visit): bool => $visit->lateAssessment);
        self::assertGreaterThan(\count($refilled), \count($repeated), 'known visits');
        self::assertNotSame([], $refilled, 'late assessments');
        self::assertSame(\count($generated->visits), \count($first->rows) + \count($second->rows) - \count($repeated));
    }

    public function testExportFileHasManifestHeaderAndKeyedRows(): void
    {
        $key = SyntheticEncounterKey::forHospital(740, 'a');
        $export = new EdVisitExport('x', [['visit' => $this->visit('1001', '2026-10-05T08:00'), 'cells' => $this->visit('1001', '2026-10-05T08:00')->cells]]);

        $lines = explode("\n", $export->content($key, '1.0.2'));

        self::assertSame(sprintf('#encounter-exchange;schema=ed_visit;schema_version=1;profile=synthetic;profile_version=1;tool=1.0.2;key_check=%s;fingerprint=ed-visit:v1;rows=1', $key->checkValue()), $lines[0]);
        $header = array_map(static fn (EncounterField $field): string => $field->name, new EdVisitDimension()->fields(1));
        self::assertSame(implode(';', $header), $lines[1]);
        $row = array_combine($header, explode(';', $lines[2]));
        self::assertSame($key->visitFingerprint('1001', 'assessment', '2026-10-05T08:07:00'), $row['visit_fingerprint']);
        self::assertSame($key->caseKey('1001'), $row['case_key']);
        self::assertSame('2026-10-05T08:00', $row['ed_admission_at']);
        self::assertSame('', $lines[3], 'Final newline.');
        self::assertCount(4, $lines);
    }

    public function testTruthListsBothFingerprintsOfALateAssessment(): void
    {
        $key = SyntheticEncounterKey::forHospital(740, 'a');
        $truth = SyntheticEncounterTruth::of(new GeneratedEncounters([$this->visit('1003', '2026-10-15T10:00', late: true)], [7]), $key);

        self::assertSame([
            $key->visitFingerprint('1003', 'admission', '2026-10-15T10:00'),
            $key->visitFingerprint('1003', 'assessment', '2026-10-15T10:07'),
        ], $truth['visits'][0]['visit_fingerprints']);
        self::assertSame('self_presenter', $truth['visits'][0]['kind']);
        self::assertSame([7], $truth['allocations_without_visit']);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function fingerprintVectors(): iterable
    {
        foreach (self::vectorFile()['vectors'] as $vector) {
            yield $vector['input'] => [$vector['caseNumber'], $vector['input'], $vector['visitFingerprint']];
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function caseKeyVectors(): iterable
    {
        foreach (self::vectorFile()['vectors'] as $vector) {
            yield $vector['input'] => [$vector['caseNumber'], $vector['caseKey']];
        }
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function otherHospitalsAndSeeds(): iterable
    {
        yield 'another hospital' => [740, 'b'];
        yield 'another seed' => [741, 'a'];
    }

    /**
     * @return array{key: string, keyCheck: string, vectors: list<array{caseNumber: string, input: string, visitFingerprint: string, caseKey: string}>}
     */
    private static function vectorFile(): array
    {
        /** @var array{key: string, keyCheck: string, vectors: list<array{caseNumber: string, input: string, visitFingerprint: string, caseKey: string}>} $data */
        $data = json_decode((string) file_get_contents(self::VECTORS), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    private function visit(string $caseNumber, string $admission, bool $late = false): SyntheticVisit
    {
        $at = new \DateTimeImmutable($admission);

        return new SyntheticVisit($caseNumber, SyntheticVisitKind::SelfPresenter, [
            'age' => '40',
            'sex' => 'F',
            'arrival_mode' => 'self',
            'ed_admission_at' => $at->format(SyntheticVisit::TIMESTAMP_FORMAT),
            'first_assessment_contact_at' => $at->modify('+7 minutes')->format(SyntheticVisit::TIMESTAMP_FORMAT),
            'mts_category' => 'green',
        ], lateAssessment: $late);
    }

    /**
     * @return list<string>
     */
    private function caseNumbers(EdVisitExport $export): array
    {
        return array_map(static fn (SyntheticVisit $visit): string => $visit->caseNumber, $export->visits());
    }
}
