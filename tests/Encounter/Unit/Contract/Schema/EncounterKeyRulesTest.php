<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Contract\Schema;

use App\Encounter\Contract\Schema\EncounterKeyRules;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Key rules come from the dimension (#1301), shown with the synthetic `inpatient_stay` schema. Two schemas share
 * the case key, so records of one case find the same encounter; each schema keeps its own fingerprint rule. Key
 * and case numbers of fingerprint-vectors.json. ED visit key rules, including the shared case key:
 * plugins/ed-visit/tests/Unit/Application/Dimension/EdVisitDimensionTest.php.
 */
final class EncounterKeyRulesTest extends TestCase
{
    private const string KEY_HEX = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

    #[DataProvider('caseNumbers')]
    public function testCaseKeyInputUsesTheDigitsOfTheCaseNumber(string $caseNumber): void
    {
        $rules = new InpatientStayDimension()->keyRules(1);

        $input = $rules->caseKeyInput($caseNumber);

        self::assertSame('case:v1|00012345', $input);
    }

    #[DataProvider('caseNumbers')]
    public function testTwoSchemasShareTheCaseKeyForTheSameNormalisedCaseNumber(string $caseNumber): void
    {
        $visit = new TestVisitDimension()->keyRules(1);
        $stay = new InpatientStayDimension()->keyRules(1);

        $stayInput = $stay->caseKeyInput($caseNumber);

        self::assertSame($visit->caseKeyInput($caseNumber), $stayInput);
    }

    #[DataProvider('caseNumbers')]
    public function testCaseKeyMatchesTheFingerprintVectors(string $caseNumber): void
    {
        $key = (string) hex2bin(self::KEY_HEX);
        $rules = new InpatientStayDimension()->keyRules(1);

        $caseKey = hash_hmac('sha256', $rules->caseKeyInput($caseNumber), $key);

        // The case key of the first two vectors.
        self::assertSame('2bf3f27f2fc648f1fa7a509494a18f4d38bb2408aa15015865c5466f610d1ded', $caseKey);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function caseNumbers(): iterable
    {
        yield 'digits only' => ['00012345'];
        yield 'with separator' => ['0001-2345'];
    }

    public function testFingerprintInputJoinsRuleAndParts(): void
    {
        $rules = new InpatientStayDimension()->keyRules(1);

        $input = $rules->fingerprintInput('0001-2345', 'admission', new \DateTimeImmutable('2026-10-05T08:17:05'));

        self::assertSame('inpatient-stay:v1|00012345|2026-10-05T08:17:05', $input);
    }

    public function testFingerprintFieldComesFromTheSchema(): void
    {
        $rules = new InpatientStayDimension()->keyRules(1);

        $field = $rules->fingerprintField;

        self::assertSame('stay_fingerprint', $field);
    }

    public function testKeyRulesUseAFingerprintRuleOfTheSchema(): void
    {
        $dimension = new InpatientStayDimension();

        $rule = $dimension->keyRules(1)->fingerprintRule;

        self::assertContains($rule, $dimension->fingerprintRules(1));
    }

    public function testTheRenderedBlockIsWhatTheToolReads(): void
    {
        $rules = new InpatientStayDimension()->keyRules(1);

        $block = $rules->toArray();

        self::assertSame([
            'fingerprint' => ['field' => 'stay_fingerprint', 'rule' => 'inpatient-stay:v1', 'parts' => ['case_number', 'anchor']],
            'caseKey' => ['field' => 'case_key', 'prefix' => 'case:v1', 'parts' => ['case_number']],
        ], $block);
    }

    public function testUnknownPartIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('birth_date');

        new EncounterKeyRules('f', 'r:v1', ['birth_date'], 'case_key', 'case:v1');
    }

    public function testFingerprintWithoutAnchorIsRefused(): void
    {
        $rules = new InpatientStayDimension()->keyRules(1);

        $this->expectException(\InvalidArgumentException::class);

        $rules->fingerprintInput('1', 'admission', null);
    }
}
