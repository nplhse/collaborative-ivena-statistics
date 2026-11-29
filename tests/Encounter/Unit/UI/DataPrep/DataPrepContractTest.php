<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\UI\DataPrep;

use App\Encounter\Contract\Schema\EncounterDimensionInterface;
use App\Encounter\Contract\Schema\EncounterField;
use App\Encounter\Contract\Schema\EncounterKeyRules;
use App\Tests\Fixtures\Plugin\InpatientStay\InpatientStayDimension;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Keeps the browser tool (#1051) in line with the server: the field contract of each schema file and the
 * fingerprint vectors the JavaScript tests use, with ed_visit and the `inpatient_stay` test bundle as samples.
 * Codes of the bundled ed_visit profiles: plugins/ed-visit/tests/Unit/UI/DataPrep/EdVisitDataPrepProfileTest.php.
 */
final class DataPrepContractTest extends TestCase
{
    /** The ed_visit contribution's files in the plugin (step 4h of #1300). */
    private const string SOURCE = __DIR__.'/../../../../../plugins/ed-visit/data-prep';
    private const string FIXTURES = __DIR__.'/../../../DataPrep/fixtures';

    /** Anchor of a vector as the source writes it, `DD.MM.YYYY HH:MM[:SS]`. */
    private const string SOURCE_ANCHOR = '/^(\d{2})\.(\d{2})\.(\d{4})\s+(\d{2}):(\d{2})(?::(\d{2}))?$/';

    /**
     * @return iterable<string, array{string, EncounterDimensionInterface}>
     */
    public static function schemaFiles(): iterable
    {
        yield 'ed_visit' => [self::SOURCE.'/schema/ed_visit.v1.json', new EdVisitDimension()];
        yield 'inpatient_stay (test bundle)' => [__DIR__.'/../../../../Fixtures/Plugin/InpatientStay/data-prep/inpatient_stay.v1.json', new InpatientStayDimension()];
    }

    #[DataProvider('schemaFiles')]
    public function testToolSchemaNamesTheSchemaOfItsDimension(string $file, EncounterDimensionInterface $dimension): void
    {
        $schema = self::json($file);

        self::assertSame($dimension->schema(), $schema['schema']);
    }

    #[DataProvider('schemaFiles')]
    public function testToolSchemaDescribesVersionOne(string $file, EncounterDimensionInterface $dimension): void
    {
        $schema = self::json($file);

        self::assertSame(1, $schema['version']);
    }

    #[DataProvider('schemaFiles')]
    public function testToolSchemaFieldsMatchItsDimension(string $file, EncounterDimensionInterface $dimension): void
    {
        $expected = array_map($this->toolField(...), $dimension->fields(1));

        $schema = self::json($file);

        self::assertEquals($expected, $schema['fields'], 'Regenerate the schema file from its dimension.');
    }

    #[DataProvider('schemaFiles')]
    public function testToolSchemaHasNoKeyRules(string $file, EncounterDimensionInterface $dimension): void
    {
        $schema = self::json($file);

        self::assertArrayNotHasKey('keys', $schema, 'Key rules come from the dimension (#1301).');
    }

    /**
     * The vectors the JavaScript tests check against follow the key rules of the dimension (#1301).
     */
    public function testKeyCheckOfTheVectorsFollowsTheirKey(): void
    {
        $data = self::json(self::FIXTURES.'/fingerprint-vectors.json');

        $keyCheck = hash_hmac('sha256', 'encounter-key-check', $this->vectorKey());

        self::assertSame($keyCheck, $data['keyCheck']);
    }

    public function testKeysBlockOfTheVectorsIsWhatTheRendererWrites(): void
    {
        $data = self::json(self::FIXTURES.'/fingerprint-vectors.json');

        $keys = $this->rules()->toArray();

        // The JS tests read the keys block from the vectors; it is what the renderer writes for ed_visit v1.
        self::assertSame($keys, $data['keys']);
    }

    public function testTheFixtureHasVectors(): void
    {
        $data = self::json(self::FIXTURES.'/fingerprint-vectors.json');

        $vectors = $data['vectors'];

        self::assertNotEmpty($vectors);
    }

    /**
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function testVectorAnchorIsASourceTimestamp(array $vector): void
    {
        $matched = preg_match(self::SOURCE_ANCHOR, (string) $vector['anchor']);

        self::assertSame(1, $matched);
    }

    /**
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function testVectorInputFollowsTheFingerprintRule(array $vector): void
    {
        $input = $this->rules()->fingerprintInput((string) $vector['caseNumber'], (string) $vector['anchorSource'], $this->anchor((string) $vector['anchor']));

        self::assertSame($input, $vector['input']);
    }

    /**
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function testVectorVisitFingerprintIsTheHmacOfItsInput(array $vector): void
    {
        $input = $this->rules()->fingerprintInput((string) $vector['caseNumber'], (string) $vector['anchorSource'], $this->anchor((string) $vector['anchor']));

        $fingerprint = hash_hmac('sha256', $input, $this->vectorKey());

        self::assertSame($fingerprint, $vector['visitFingerprint']);
    }

    /**
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function testVectorCaseKeyIsTheHmacOfTheCaseKeyInput(array $vector): void
    {
        $input = $this->rules()->caseKeyInput((string) $vector['caseNumber']);

        $caseKey = hash_hmac('sha256', $input, $this->vectorKey());

        self::assertSame($caseKey, $vector['caseKey']);
    }

    /**
     * @param array<string, mixed> $vector
     */
    #[DataProvider('vectors')]
    public function testVectorCaseKeyInputUsesTheDigitsOfTheCaseNumber(array $vector): void
    {
        $input = $this->rules()->caseKeyInput((string) $vector['caseNumber']);

        self::assertSame('case:v1|'.preg_replace('/\D/', '', (string) $vector['caseNumber']), $input);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function vectors(): iterable
    {
        /** @var list<array<string, mixed>> $vectors */
        $vectors = self::json(self::FIXTURES.'/fingerprint-vectors.json')['vectors'];
        foreach ($vectors as $index => $vector) {
            yield 'vector '.$index => [$vector];
        }
    }

    /**
     * The field entry the tool reads from a schema file: optional parts only when set.
     *
     * @return array<string, mixed>
     */
    private function toolField(EncounterField $field): array
    {
        $entry = ['name' => $field->name, 'type' => $field->type->value];
        if ($field->required) {
            $entry['required'] = true;
        }
        if ([] !== $field->allowedValues) {
            $entry['values'] = $field->allowedValues;
        }
        if (null !== $field->min) {
            $entry['min'] = $field->min;
        }
        if (null !== $field->max) {
            $entry['max'] = $field->max;
        }

        return $entry;
    }

    private function rules(): EncounterKeyRules
    {
        return new EdVisitDimension()->keyRules(1);
    }

    private function vectorKey(): string
    {
        return (string) hex2bin((string) self::json(self::FIXTURES.'/fingerprint-vectors.json')['key']);
    }

    private function anchor(string $source): \DateTimeImmutable
    {
        if (1 !== preg_match(self::SOURCE_ANCHOR, $source, $m)) {
            throw new \InvalidArgumentException(sprintf('Anchor "%s" is no source timestamp.', $source));
        }

        return new \DateTimeImmutable(sprintf('%s-%s-%sT%s:%s:%s', $m[3], $m[2], $m[1], $m[4], $m[5], '' === ($m[6] ?? '') ? '00' : $m[6]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $path): array
    {
        /* @var array<string, mixed> */
        return json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);
    }
}
