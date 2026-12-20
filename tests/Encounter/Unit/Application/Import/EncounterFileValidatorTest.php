<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Application\Import;

use App\Encounter\Application\Dimension\EncounterDimensionRegistry;
use App\Encounter\Application\Import\EncounterFileReader;
use App\Encounter\Application\Import\EncounterFileRejectedException;
use App\Encounter\Application\Import\EncounterFileValidator;
use App\Encounter\Application\Import\IdentifyingContentDetector;
use App\Encounter\Domain\Enum\EncounterFileRejection;
use App\Tests\Fixtures\Plugin\InpatientStay\TestVisitDimension;
use App\Tests\Support\Encounter\EncounterFileBuilder;
use App\Tests\Support\Encounter\TestVisitFileBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * File-level checks: every finding rejects the whole file (ADR 026, #1048), shown with the test schema `test_visit`.
 */
final class EncounterFileValidatorTest extends TestCase
{
    public function testValidFileReturnsManifestAndFieldsOfItsVersion(): void
    {
        $content = TestVisitFileBuilder::create()
            ->visit('a', '2026-10-01T08:15')
            ->visit('b', '2026-10-02T09:30')
            ->build();

        [$manifest, $fields] = $this->validate($content);

        self::assertSame(TestVisitDimension::SCHEMA, $manifest->schema);
        self::assertSame(1, $manifest->schemaVersion);
        self::assertSame('synthetic', $manifest->profile);
        self::assertSame('1.0.0', $manifest->toolVersion);
        self::assertSame(TestVisitFileBuilder::KEY_CHECK, $manifest->keyCheck);
        self::assertSame(2, $manifest->rows);
        self::assertCount(\count(TestVisitDimension::header()), $fields);
    }

    public function testCrlfLineEndingsAndByteOrderMarkAreAccepted(): void
    {
        $content = "\xEF\xBB\xBF".str_replace("\n", "\r\n", TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build());

        [$manifest] = $this->validate($content);

        self::assertSame(1, $manifest->rows);
    }

    public function testTheOldColumnNameSexIsReadAsGender(): void
    {
        $content = TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build();
        $lines = explode("\n", $content);
        $lines[1] = str_replace('gender', 'sex', $lines[1]);

        [$manifest] = $this->validate(implode("\n", $lines));

        self::assertSame(1, $manifest->rows);
    }

    public function testNewerToolVersionIsAccepted(): void
    {
        $content = TestVisitFileBuilder::create()->manifest('tool', '1.10.0')->visit('a', '2026-10-01T08:15')->build();

        [$manifest] = $this->validate($content);

        self::assertSame('1.10.0', $manifest->toolVersion);
    }

    /**
     * @return iterable<string, array{string, EncounterFileRejection}>
     */
    public static function rejectedFiles(): iterable
    {
        $valid = static fn (): TestVisitFileBuilder => TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15');
        $header = TestVisitDimension::header();

        yield 'raw vendor export without manifest' => [EncounterFileBuilder::rawVendorExport(), EncounterFileRejection::RawExport];
        yield 'canonical header without manifest line' => [implode(';', $header)."\n", EncounterFileRejection::RawExport];
        yield 'identifying source column behind a manifest' => [$valid()->header([...$header, 'Patientenname'])->build(), EncounterFileRejection::RawExport];
        yield 'date in a non-date field' => [$valid()->visit('b', '2026-10-01T09:00', overrides: ['age' => '01.02.1970'])->build(), EncounterFileRejection::IdentifyingContent];
        yield 'name in a code field' => [$valid()->visit('b', '2026-10-01T09:00', overrides: ['gender' => 'Muster, Erika'])->build(), EncounterFileRejection::IdentifyingContent];
        yield 'title and name in a code field' => [$valid()->visit('b', '2026-10-01T09:00', overrides: ['gender' => 'Dr. Muster'])->build(), EncounterFileRejection::IdentifyingContent];
        yield 'long free text' => [$valid()->visit('b', '2026-10-01T09:00', overrides: ['gender' => str_repeat('Schmerzen ', 7)])->build(), EncounterFileRejection::IdentifyingContent];
        yield 'not UTF-8' => [$valid()->visit('b', '2026-10-01T09:00', overrides: ['gender' => "Bauch\xFC"])->build(), EncounterFileRejection::EncodingInvalid];
        yield 'manifest without key check' => [$valid()->manifest('key_check', null)->build(), EncounterFileRejection::ManifestInvalid];
        yield 'manifest with malformed key check' => [$valid()->manifest('key_check', 'xyz')->build(), EncounterFileRejection::ManifestInvalid];
        yield 'manifest key twice' => [str_replace(';rows=', ';schema=test_visit;rows=', $valid()->build()), EncounterFileRejection::ManifestInvalid];
        yield 'manifest part without value' => [str_replace(';rows=', ';broken;rows=', $valid()->build()), EncounterFileRejection::ManifestInvalid];
        yield 'rows not a number' => [$valid()->manifest('rows', 'many')->build(), EncounterFileRejection::ManifestInvalid];
        yield 'malformed tool version' => [$valid()->manifest('tool', 'latest')->build(), EncounterFileRejection::ManifestInvalid];
        yield 'unknown schema' => [$valid()->manifest('schema', 'inpatient_stay')->build(), EncounterFileRejection::SchemaUnsupported];
        yield 'unknown schema version' => [$valid()->manifest('schema_version', '2')->build(), EncounterFileRejection::SchemaUnsupported];
        yield 'malformed profile' => [$valid()->manifest('profile', 'ORBIS MTS')->build(), EncounterFileRejection::ProfileUnsupported];
        yield 'tool below minimum version' => [$valid()->manifest('tool', '0.9.9')->build(), EncounterFileRejection::ToolVersionTooOld];
        yield 'unknown fingerprint rule' => [$valid()->manifest('fingerprint', 'test-visit:v2')->build(), EncounterFileRejection::FingerprintRuleUnsupported];
        yield 'missing column' => [$valid()->header(\array_slice($header, 0, -1))->build(), EncounterFileRejection::HeaderMismatch];
        yield 'columns in another order' => [$valid()->header([$header[1], $header[0], ...\array_slice($header, 2)])->build(), EncounterFileRejection::HeaderMismatch];
        yield 'extra harmless column' => [$valid()->header([...$header, 'extra'])->build(), EncounterFileRejection::HeaderMismatch];
        yield 'more rows than declared' => [$valid()->visit('b', '2026-10-01T09:00')->declaredRows(1)->build(), EncounterFileRejection::RowCountMismatch];
    }

    #[DataProvider('rejectedFiles')]
    public function testFileIsRejectedAsAWhole(string $content, EncounterFileRejection $expected): void
    {
        // The whole message is the reason code, so no file content (such as "Muster") reaches it.
        $this->expectException(EncounterFileRejectedException::class);
        $this->expectExceptionMessageMatches('/^Encounter file rejected: '.preg_quote($expected->value, '/').'\.$/');

        $this->validate($content);
    }

    public function testSchemaMustMatchTheSchemaChosenAtUpload(): void
    {
        $content = TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15')->build();

        $this->expectExceptionObject(new EncounterFileRejectedException(EncounterFileRejection::SchemaUnsupported));

        $this->validate($content, 'inpatient_stay');
    }

    public function testIdentifyingContentIsFoundEvenWhenTheManifestIsAlsoWrong(): void
    {
        $content = TestVisitFileBuilder::create()
            ->manifest('tool', '0.1.0')
            ->visit('a', '2026-10-01T08:15', overrides: ['age' => '1970-02-01'])
            ->build();

        $this->expectExceptionObject(new EncounterFileRejectedException(EncounterFileRejection::IdentifyingContent));

        $this->validate($content);
    }

    public function testTimestampsInTimestampFieldsAreNoFinding(): void
    {
        $content = TestVisitFileBuilder::create()->visit('a', '2026-10-01T08:15', overrides: ['arrived_at' => '2026-10-01T08:10'])->build();

        [$manifest] = $this->validate($content);

        self::assertSame(1, $manifest->rows);
    }

    /**
     * @return array{0: \App\Encounter\Application\Import\EncounterManifest, 1: list<\App\Encounter\Contract\Schema\EncounterField>}
     */
    private function validate(string $content, string $schema = TestVisitDimension::SCHEMA): array
    {
        $validator = new EncounterFileValidator(
            new EncounterDimensionRegistry([new TestVisitDimension()]),
            new IdentifyingContentDetector(),
            '1.0.0',
        );

        return $validator->validate(new EncounterFileReader()->read($content), $schema);
    }
}
