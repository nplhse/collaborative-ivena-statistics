<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\Explore;

use App\Allocation\Application\DTO\DataCatalog\CatalogCode;
use App\Allocation\Application\DTO\DataCatalog\CatalogObject;
use App\Allocation\Application\DTO\DataCatalog\CatalogVariable;
use App\Allocation\Application\Explore\DataCatalog\DataCatalog;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogMetadataResolver;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogRegistry;
use App\Allocation\Application\Explore\DataCatalog\DataCatalogType;
use App\Allocation\Application\Explore\DataCatalog\DataObjectDefinition;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Allocation\Domain\Enum\HospitalSize;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every documented variable of every registered contributor must point to a mapped field; the
 * hand-written expectations guard the derivation from the Doctrine mapping (#1415).
 */
final class DataCatalogMetadataTest extends KernelTestCase
{
    public function testEveryObjectDocumentsVariables(): void
    {
        $objects = $this->objects();

        $withoutVariables = array_values(array_map(
            static fn (CatalogObject $object): string => $object->key,
            array_filter($objects, static fn (CatalogObject $object): bool => 0 === $object->variableCount()),
        ));

        self::assertNotEmpty($objects);
        self::assertSame([], $withoutVariables);
    }

    /**
     * The raw indications are the only references without a catalog entry to link to; every other reference of every
     * object links to its entry. The page renders these links, DataCatalogControllerTest checks one of them.
     */
    public function testEveryReferenceLinksToAnEntryExceptRawIndications(): void
    {
        $everyoneGranted = new readonly class implements AuthorizationCheckerInterface {
            #[\Override]
            public function isGranted(mixed $attribute, mixed $subject = null, ?AccessDecision $accessDecision = null): bool
            {
                return true;
            }
        };
        $catalog = new DataCatalog(self::getContainer()->get(DataCatalogRegistry::class), self::getContainer()->get(DataCatalogMetadataResolver::class), $everyoneGranted);

        $unlinked = [];
        foreach ($catalog->visibleObjects() as $object) {
            foreach ($object->groups as $group) {
                foreach ($group->variables as $variable) {
                    if (null !== $variable->referenceClass && null === $variable->referenceObjectKey) {
                        $unlinked[] = $variable->key;
                    }
                }
            }
        }
        sort($unlinked);

        self::assertSame(['allocation.indication_raw', 'allocation.secondary_indication_raw', 'mci_case.indication_raw'], $unlinked);
    }

    #[DataProvider('variableCountProvider')]
    public function testAnObjectDocumentsItsNumberOfVariables(string $key, int $expected): void
    {
        self::assertSame($expected, $this->object($key)->variableCount());
    }

    /**
     * @return array<string, array{key: string, expected: int}>
     */
    public static function variableCountProvider(): array
    {
        return [
            'allocation' => ['key' => 'allocation', 'expected' => 36],
            'MCI case' => ['key' => 'mci_case', 'expected' => 26],
            'hospital' => ['key' => 'hospital', 'expected' => 16],
            'dispatch area' => ['key' => 'dispatch_area', 'expected' => 5],
            'state' => ['key' => 'state', 'expected' => 4],
            'normalized indication' => ['key' => 'indication_normalized', 'expected' => 5],
            'indication group' => ['key' => 'indication_group', 'expected' => 5],
            'speciality' => ['key' => 'speciality', 'expected' => 4],
            'department' => ['key' => 'department', 'expected' => 4],
            'assignment' => ['key' => 'assignment', 'expected' => 4],
            'infection' => ['key' => 'infection', 'expected' => 4],
            'occasion' => ['key' => 'occasion', 'expected' => 4],
            'secondary transport' => ['key' => 'secondary_transport', 'expected' => 4],
            'vehicle' => ['key' => 'vehicle', 'expected' => 10],
            'vehicle of an allocation' => ['key' => 'allocation_vehicle', 'expected' => 5],
        ];
    }

    /**
     * @param array{string, string, DataCatalogType, bool} $expected table, column, type, nullable
     */
    #[DataProvider('columnProvider')]
    public function testAVariableMatchesItsColumn(string $path, array $expected): void
    {
        $variable = $this->variableAt($path);

        self::assertSame($expected, [$variable->table, $variable->column, $variable->type, $variable->nullable]);
    }

    /**
     * @return array<string, array{path: string, expected: array{string, string, DataCatalogType, bool}}>
     */
    public static function columnProvider(): array
    {
        $rows = [
            'allocation.id' => ['allocation', 'id', DataCatalogType::INTEGER, false],
            'allocation.urgency' => ['allocation', 'urgency', DataCatalogType::CODE, false],
            'allocation.created_at' => ['allocation', 'created_at', DataCatalogType::DATETIME, false],
            'allocation.assessment_airway' => ['assessment', 'airway', DataCatalogType::CODE, true],
            'allocation.free_text_pathogens' => ['allocation', 'free_text_pathogens', DataCatalogType::CODE_SET, true],
            'vehicle.status' => ['vehicle', 'status', DataCatalogType::CODE, false],
            'mci_case.id' => ['mci_case', 'id', DataCatalogType::INTEGER, false],
            'mci_case.mci_id' => ['mci_case', 'mci_id', DataCatalogType::TEXT, false],
            'hospital.size' => ['hospital', 'size', DataCatalogType::CODE, false],
            'hospital.postal_code' => ['hospital', 'address_postal_code', DataCatalogType::TEXT, false],
            'hospital.latitude' => ['hospital', 'latitude', DataCatalogType::DECIMAL, true],
            'hospital.created_at' => ['hospital', 'created_at', DataCatalogType::DATETIME, false],
            'hospital.updated_at' => ['hospital', 'updated_at', DataCatalogType::DATETIME, true],
            'state.name' => ['state', 'name', DataCatalogType::TEXT, false],
            'dispatch_area.name' => ['dispatch_area', 'name', DataCatalogType::TEXT, false],
            'speciality.name' => ['speciality', 'name', DataCatalogType::TEXT, false],
            'department.name' => ['department', 'name', DataCatalogType::TEXT, false],
            'assignment.name' => ['assignment', 'name', DataCatalogType::TEXT, false],
            'infection.name' => ['infection', 'name', DataCatalogType::TEXT, false],
            'occasion.id' => ['occasion', 'id', DataCatalogType::INTEGER, false],
            'occasion.name' => ['occasion', 'name', DataCatalogType::TEXT, false],
            'secondary_transport.name' => ['secondary_transport', 'name', DataCatalogType::TEXT, false],
            'indication_normalized.code' => ['indication_normalized', 'code', DataCatalogType::INTEGER, false],
            'indication_group.category' => ['indication_group', 'category', DataCatalogType::TEXT, true],
            'encounter.id' => ['encounter', 'id', DataCatalogType::INTEGER, false],
            'encounter.gender' => ['encounter', 'gender', DataCatalogType::CODE, false],
            'encounter.created_at' => ['encounter', 'created_at', DataCatalogType::DATETIME, false],
        ];

        $cases = [];
        foreach ($rows as $path => $expected) {
            $cases[$path] = ['path' => $path, 'expected' => $expected];
        }

        return $cases;
    }

    /**
     * @param array{string, bool, string} $expected column, nullable, referenced table
     */
    #[DataProvider('referenceProvider')]
    public function testAReferenceVariableNamesTheReferencedTable(string $path, array $expected): void
    {
        $variable = $this->variableAt($path);

        self::assertSame(DataCatalogType::REFERENCE, $variable->type);
        self::assertSame($expected, [$variable->column, $variable->nullable, $variable->referenceTable]);
    }

    /**
     * @return array<string, array{path: string, expected: array{string, bool, string}}>
     */
    public static function referenceProvider(): array
    {
        return [
            'allocation.occasion' => ['path' => 'allocation.occasion', 'expected' => ['occasion_id', true, 'occasion']],
            'mci_case.hospital' => ['path' => 'mci_case.hospital', 'expected' => ['hospital_id', false, 'hospital']],
            'dispatch_area.state' => ['path' => 'dispatch_area.state', 'expected' => ['state_id', false, 'state']],
            'encounter.allocation' => ['path' => 'encounter.allocation', 'expected' => ['allocation_id', true, 'allocation']],
        ];
    }

    #[DataProvider('ageProvider')]
    public function testAgeVariablesAreIntegersWithTheirRange(string $path, bool $nullable, int $min, int $max): void
    {
        $age = $this->variableAt($path);

        self::assertSame([DataCatalogType::INTEGER, $nullable, $min, $max], [$age->type, $age->nullable, $age->range?->min, $age->range?->max]);
    }

    /**
     * Allocations and MCI cases accept 0–99 like the import (0 = infants, #127, #2107); encounters keep the age as the source documents it (#1981).
     *
     * @return array<string, array{path: string, nullable: bool, min: int, max: int}>
     */
    public static function ageProvider(): array
    {
        return [
            'allocation' => ['path' => 'allocation.age', 'nullable' => false, 'min' => 0, 'max' => 99],
            'mci case' => ['path' => 'mci_case.age', 'nullable' => true, 'min' => 0, 'max' => 99],
            'encounter' => ['path' => 'encounter.age', 'nullable' => false, 'min' => 0, 'max' => 130],
        ];
    }

    /**
     * @param list<string>           $codes
     * @param array{string, ?string} $firstLabel label key and domain of the first code
     */
    #[DataProvider('codeProvider')]
    public function testACodeVariableListsItsCodesWithLabels(string $path, array $codes, array $firstLabel): void
    {
        $variable = $this->variableAt($path);

        self::assertSame($codes, array_map(static fn (CatalogCode $code): string => $code->code, $variable->codes));
        self::assertSame($firstLabel, [$variable->codes[0]->labelKey, $variable->codes[0]->domain]);
    }

    /**
     * @return array<string, array{path: string, codes: list<string>, firstLabel: array{string, ?string}}>
     */
    public static function codeProvider(): array
    {
        return [
            'urgency' => [
                'path' => 'allocation.urgency',
                'codes' => array_map(static fn (AllocationUrgency $case): string => (string) $case->value, AllocationUrgency::cases()),
                'firstLabel' => ['label.urgency.emergency', 'messages'],
            ],
            'hospital size' => [
                'path' => 'hospital.size',
                'codes' => array_map(static fn (HospitalSize $case): string => $case->value, HospitalSize::cases()),
                'firstLabel' => ['hospital.size.Small', 'allocation'],
            ],
            'encounter gender' => [
                'path' => 'encounter.gender',
                'codes' => ['M', 'F', 'X'],
                'firstLabel' => ['encounter.review.value.gender_M', 'encounter'],
            ],
        ];
    }

    #[DataProvider('recordProvider')]
    public function testARecordGroupEndsTheObjectWithoutARecordTimestamp(string $key): void
    {
        $object = $this->object($key);

        self::assertSame('record', array_last($object->groups)->key);
        self::assertNull($object->variable($key.'.updated_at'));
    }

    /**
     * @return array<string, array{key: string}>
     */
    public static function recordProvider(): array
    {
        return ['allocation' => ['key' => 'allocation'], 'mci case' => ['key' => 'mci_case']];
    }

    public function testEncounterVariablesBelongToTheEncounterDomain(): void
    {
        self::assertSame('encounter', $this->object('encounter')->domain);
    }

    public function testStorageTypeIsTheColumnDeclarationOfThePlatform(): void
    {
        $expected = [
            'allocation.urgency' => 'int',
            'allocation.gender' => 'varchar(255)',
            'allocation.is_cpr' => 'boolean',
            'allocation.created_at' => 'timestamp(0) without time zone',
            'allocation.hospital' => 'int',
            'hospital.latitude' => 'double precision',
            'hospital.postal_code' => 'varchar(255)', // default length of the schema tool
            'indication_group.category' => 'varchar(120)',
            'encounter.gender' => 'varchar(1)',
        ];

        $actual = array_map(fn (string $path): ?string => $this->variableAt($path)->storageType, array_combine(array_keys($expected), array_keys($expected)));

        self::assertSame($expected, $actual);
    }

    public function testTranslationsExistInEnglishAndGerman(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);

        $missing = [];
        foreach (['en', 'de'] as $locale) {
            $catalogue = $translator->getCatalogue($locale);
            foreach ($this->translationKeys() as [$key, $domain]) {
                if (!$catalogue->has($key, $domain)) {
                    $missing[] = sprintf('%s: %s (%s)', $locale, $key, $domain);
                }
            }
        }

        self::assertSame([], $missing);
    }

    /**
     * @return list<array{string, string}> key and domain
     */
    private function translationKeys(): array
    {
        $keys = [];
        foreach ($this->objects() as $object) {
            $objectKeys = [$object->titleKey(), $object->descriptionKey()];
            foreach ($object->groups as $group) {
                $objectKeys[] = $group->labelKey();
                foreach ($group->variables as $variable) {
                    $objectKeys[] = $variable->labelKey();
                    $objectKeys[] = $variable->descriptionKey();
                    $objectKeys[] = $variable->type->labelKey();
                    if (null !== $variable->range?->unitKey) {
                        $objectKeys[] = $variable->range->unitKey;
                    }
                    foreach ($variable->codes as $code) {
                        if (null !== $code->labelKey && null !== $code->domain) {
                            $keys[] = [$code->labelKey, $code->domain];
                        }
                    }
                }
            }

            foreach ($objectKeys as $key) {
                $keys[] = [$key, str_starts_with($key, 'data_catalog.type.') ? 'allocation' : $object->domain];
            }
        }

        return $keys;
    }

    private function variableAt(string $path): CatalogVariable
    {
        return $this->variable($this->object(explode('.', $path)[0]), $path);
    }

    /**
     * @return list<CatalogObject>
     */
    private function objects(): array
    {
        $resolver = self::getContainer()->get(DataCatalogMetadataResolver::class);

        return array_map(
            static fn (DataObjectDefinition $definition): CatalogObject => $resolver->resolve($definition),
            self::getContainer()->get(DataCatalogRegistry::class)->definitions(),
        );
    }

    private function object(string $key): CatalogObject
    {
        foreach ($this->objects() as $object) {
            if ($object->key === $key) {
                return $object;
            }
        }

        self::fail('Missing data catalog object '.$key);
    }

    private function variable(CatalogObject $object, string $key): CatalogVariable
    {
        $variable = $object->variable($key);
        self::assertInstanceOf(CatalogVariable::class, $variable, $key);

        return $variable;
    }
}
