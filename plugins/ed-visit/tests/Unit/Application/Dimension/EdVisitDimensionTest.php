<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\Application\Dimension;

use App\Encounter\Contract\Schema\EncounterField;
use App\Encounter\Contract\Schema\EncounterFieldType;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Field contract and key rules of schema `ed_visit` v1 (exchange-format.md). The case key input `case:v1|…` is the
 * one other schemas share (core: tests/Encounter/Unit/Contract/Schema/EncounterKeyRulesTest.php).
 */
final class EdVisitDimensionTest extends TestCase
{
    public function testEdVisitHasVersionOne(): void
    {
        $dimension = new EdVisitDimension();

        $schemaAndVersions = [$dimension->schema(), $dimension->versions()];

        self::assertSame(['ed_visit', [1]], $schemaAndVersions);
    }

    public function testEdVisitV1HeaderMatchesTheExchangeFormat(): void
    {
        $dimension = new EdVisitDimension();

        $names = array_map(static fn (EncounterField $field): string => $field->name, $dimension->fields(1));

        // Order and names as in docs/exchange-format.md of the plugin.
        self::assertSame([
            'visit_fingerprint', 'case_key',
            'age', 'gender',
            'arrival_mode', 'referral_source', 'admission_type', 'case_status',
            'ed_admission_at', 'first_assessment_contact_at', 'assessment_start_at', 'assessment_end_at',
            'physician_target_at', 'first_physician_at', 'treatment_end_at', 'ed_discharge_at',
            'admin_admission_at', 'admin_discharge_at', 'pre_inpatient_admission_at',
            'mts_category', 'mts_diagram', 'mts_indicator', 'pain_score',
            'retriage_category', 'retriage_diagram', 'retriage_indicator', 'retriage_at',
            'disposition', 'care_level', 'admitting_department',
            'vitals_reference', 'vitals_measured_at',
            'bp_systolic', 'bp_diastolic', 'heart_rate', 'temperature', 'respiratory_rate', 'glucose', 'spo2', 'gcs',
            'work_accident', 'tetanus_protected', 'isolation',
        ], $names);
    }

    public function testOnlyKeysAgeAndGenderAreRequired(): void
    {
        $fields = $this->fieldsByName();

        $required = array_keys(array_filter($fields, static fn (EncounterField $field): bool => $field->required));

        self::assertSame(['visit_fingerprint', 'case_key', 'age', 'gender'], $required);
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('codeLists')]
    public function testCodeListOfAField(string $name, array $expected): void
    {
        $field = $this->fieldsByName()[$name];

        $allowedValues = $field->allowedValues;

        self::assertSame($expected, $allowedValues);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function codeLists(): iterable
    {
        yield 'gender' => ['gender', ['M', 'F', 'X']];
        yield 'care level' => ['care_level', ['ward', 'monitoring', 'icu', 'or', 'unknown']];
    }

    public function testIsolationIsACodeSet(): void
    {
        $field = $this->fieldsByName()['isolation'];

        $type = $field->type;

        self::assertSame(EncounterFieldType::CodeSet, $type);
    }

    public function testIsolationAllowsTuberculosis(): void
    {
        $field = $this->fieldsByName()['isolation'];

        $allowedValues = $field->allowedValues;

        self::assertContains('tb', $allowedValues);
    }

    /**
     * @param array{int|float, int|float} $expected
     */
    #[DataProvider('ranges')]
    public function testRangeOfAField(string $name, array $expected): void
    {
        $field = $this->fieldsByName()[$name];

        $range = [$field->min, $field->max];

        self::assertSame($expected, $range);
    }

    /**
     * @return iterable<string, array{string, array{int|float, int|float}}>
     */
    public static function ranges(): iterable
    {
        yield 'age' => ['age', [0, 130]];
        yield 'temperature' => ['temperature', [25.0, 45.0]];
    }

    public function testUnknownVersionIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new EdVisitDimension()->fields(2);
    }

    public function testFingerprintInputCoversCaseNumberAnchorSourceAndAnchor(): void
    {
        $rules = new EdVisitDimension()->keyRules(1);

        $input = $rules->fingerprintInput('0001-2345', 'assessment', new \DateTimeImmutable('2026-10-05T08:17:05'));

        self::assertSame('ed-visit:v1|00012345|assessment|2026-10-05T08:17:05', $input);
    }

    public function testFingerprintIsStoredAsVisitFingerprint(): void
    {
        $rules = new EdVisitDimension()->keyRules(1);

        $field = $rules->fingerprintField;

        self::assertSame('visit_fingerprint', $field);
    }

    public function testKeyRulesUseAKnownFingerprintRule(): void
    {
        $dimension = new EdVisitDimension();

        $rule = $dimension->keyRules(1)->fingerprintRule;

        self::assertContains($rule, $dimension->fingerprintRules(1));
    }

    public function testCaseKeyInputUsesTheDigitsOfTheCaseNumber(): void
    {
        $rules = new EdVisitDimension()->keyRules(1);

        $input = $rules->caseKeyInput('0001-2345');

        self::assertSame('case:v1|00012345', $input);
    }

    public function testFingerprintWithoutAnchorIsRefused(): void
    {
        $rules = new EdVisitDimension()->keyRules(1);

        $this->expectException(\InvalidArgumentException::class);

        $rules->fingerprintInput('1', 'assessment', null);
    }

    /**
     * @return array<string, EncounterField>
     */
    private function fieldsByName(): array
    {
        $fields = [];
        foreach (new EdVisitDimension()->fields(1) as $field) {
            $fields[$field->name] = $field;
        }

        return $fields;
    }
}
