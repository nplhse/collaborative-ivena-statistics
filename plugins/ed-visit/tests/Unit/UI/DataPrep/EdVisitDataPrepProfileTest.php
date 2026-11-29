<?php

declare(strict_types=1);

namespace Cois\Plugin\EdVisit\Tests\Unit\UI\DataPrep;

use App\Encounter\Contract\Schema\EncounterField;
use Cois\Plugin\EdVisit\Application\Catalog\MtsCatalog;
use Cois\Plugin\EdVisit\Application\Dimension\EdVisitDimension;
use Cois\Plugin\EdVisit\Domain\Enum\CareLevel;
use Cois\Plugin\EdVisit\Domain\Enum\Disposition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The bundled profiles of the ed_visit data preparation contribution (plugins/ed-visit/data-prep/profiles) only
 * write fields and codes of schema ed_visit v1. Schema file and fingerprint vectors of the tool:
 * tests/Encounter/Unit/UI/DataPrep/DataPrepContractTest.php.
 */
final class EdVisitDataPrepProfileTest extends TestCase
{
    private const string PROFILES = __DIR__.'/../../../../data-prep/profiles';

    #[DataProvider('profiles')]
    public function testVitalsReferenceIsACodeOfTheSchema(string $file): void
    {
        $profile = self::profile($file);

        $reference = $profile['vitalsReference'];

        self::assertContains($reference, $this->fields()['vitals_reference']->allowedValues);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function profiles(): iterable
    {
        foreach (self::profileFiles() as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('targets')]
    public function testProfileFieldTargetsAFieldOfTheSchema(string $target): void
    {
        $fields = $this->fields();

        self::assertArrayHasKey($target, $fields, sprintf('Profile field "%s" is not part of ed_visit v1.', $target));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function targets(): iterable
    {
        foreach (self::rules() as [$file, $name, $rule]) {
            foreach ($rule['targets'] ?? [$name] as $target) {
                yield $file.' '.$name.' → '.$target => [$target];
            }
        }
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('codeRules')]
    public function testCodeRuleWritesOnlyCodesOfTheField(string $name, array $codes): void
    {
        $allowed = $this->fields()[$name]->allowedValues ?? [];

        $unknown = array_values(array_diff($codes, $allowed));

        self::assertSame([], $unknown, sprintf('Unknown codes for "%s".', $name));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function codeRules(): iterable
    {
        foreach (self::rules() as [$file, $name, $rule]) {
            if ('code' === $rule['type'] || 'codeSet' === $rule['type']) {
                yield $file.' '.$name => [$name, array_merge(array_values($rule['map']), array_values($rule['prefixes'] ?? []))];
            }
        }
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('catalogRules')]
    public function testCatalogRuleUsesTheSharedMtsCatalog(array $rule): void
    {
        $catalog = $rule['catalog'];

        self::assertSame(MtsCatalog::ID, $catalog, 'The tool bundles the shared MTS catalog only.');
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('catalogRules')]
    public function testCatalogRuleNamesAListOfTheBundledCatalog(array $rule): void
    {
        $catalog = MtsCatalog::bundledData();

        self::assertIsList($catalog[$rule['list']] ?? null, sprintf('Catalog list "%s/%s" is missing.', (string) $rule['catalog'], (string) $rule['list']));
    }

    /**
     * @param array<string, mixed> $rule
     */
    #[DataProvider('catalogRules')]
    public function testCatalogRuleHandlesUnlistedValuesInAKnownWay(array $rule): void
    {
        $unlisted = $rule['unlisted'];

        self::assertContains($unlisted, ['empty', 'code']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function catalogRules(): iterable
    {
        foreach (self::rules() as [$file, $name, $rule]) {
            if ('catalog' === $rule['type'] && isset($rule['catalog'])) {
                yield $file.' '.$name => [$rule];
            }
        }
    }

    #[DataProvider('dispositionTargets')]
    public function testDispositionTargetIsADisposition(string $disposition): void
    {
        $known = Disposition::tryFrom($disposition);

        self::assertNotNull($known);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dispositionTargets(): iterable
    {
        foreach (self::dispositionMaps() as $case => $target) {
            yield $case => [(string) $target['disposition']];
        }
    }

    #[DataProvider('careLevelTargets')]
    public function testCareLevelTargetIsACareLevel(string $disposition, string $careLevel): void
    {
        $known = CareLevel::tryFrom($careLevel);

        self::assertNotNull($known);
    }

    #[DataProvider('careLevelTargets')]
    public function testCareLevelIsSetOnlyForAdmissionOrTransfer(string $disposition, string $careLevel): void
    {
        $known = Disposition::from($disposition);

        self::assertContains($known, [Disposition::Admitted, Disposition::TransferredExternal]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function careLevelTargets(): iterable
    {
        foreach (self::dispositionMaps() as $case => $target) {
            if (isset($target['careLevel'])) {
                yield $case => [(string) $target['disposition'], (string) $target['careLevel']];
            }
        }
    }

    /**
     * @return list<string> file names of the bundled profiles
     */
    private static function profileFiles(): array
    {
        return array_map(basename(...), glob(self::PROFILES.'/*.json') ?: []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function profile(string $file): array
    {
        /* @var array<string, mixed> */
        return json_decode((string) file_get_contents(self::PROFILES.'/'.$file), true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<array{string, string, array<string, mixed>}> file, profile field name and rule of every profile field
     */
    private static function rules(): array
    {
        $rules = [];
        foreach (self::profileFiles() as $file) {
            /** @var array<string, array<string, mixed>> $fields */
            $fields = self::profile($file)['fields'];
            foreach ($fields as $name => $rule) {
                $rules[] = [$file, $name, $rule];
            }
        }

        return $rules;
    }

    /**
     * @return array<string, array<string, mixed>> every target of a disposition rule, keyed by profile, field and source value
     */
    private static function dispositionMaps(): array
    {
        $targets = [];
        foreach (self::rules() as [$file, $name, $rule]) {
            if ('disposition' === $rule['type']) {
                /** @var array<string, array<string, mixed>> $map */
                $map = $rule['map'];
                foreach ($map as $source => $target) {
                    $targets[$file.' '.$name.' '.$source] = $target;
                }
            }
        }

        return $targets;
    }

    /**
     * @return array<string, EncounterField>
     */
    private function fields(): array
    {
        $fields = [];
        foreach (new EdVisitDimension()->fields(1) as $field) {
            $fields[$field->name] = $field;
        }

        return $fields;
    }
}
