<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\Application\ReferenceCatalog;

use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogChecksum;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackage;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogPackageReader;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogReadResult;
use App\Allocation\Application\ReferenceCatalog\Package\ReferenceCatalogViolation;
use App\Tests\Support\ReferenceCatalog\ReferenceCatalogPackageData as Data;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

final class ReferenceCatalogPackageReaderTest extends KernelTestCase
{
    public function testReadsAValidCompletePackage(): void
    {
        $result = $this->read($this->sealed(Data::complete()));

        self::assertSame([], $result->violations);
        self::assertTrue($result->isValid());
        self::assertSame(2, $result->package->counts()['indication-raw']);
        self::assertNull($result->package->indicationsRaw[1]->target);
        self::assertSame([Data::NORMALIZED], $result->package->indicationGroups[0]->members);
        self::assertSame('faulty_catalog', $result->package->departments[0]->aliases[0]->classification);
        self::assertSame(50.11, $result->package->hospitals[0]->coordinates?->lat);
    }

    public function testChecksumDoesNotDependOnLayout(): void
    {
        $data = $this->sealed(Data::complete());

        $compact = $this->reader()->readJson(json_encode($data, \JSON_THROW_ON_ERROR));
        $pretty = $this->reader()->readJson(json_encode($data, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE));

        self::assertTrue($compact->isValid());
        self::assertTrue($pretty->isValid());
    }

    public function testRejectsInvalidJson(): void
    {
        $result = $this->reader()->readJson('{"meta": ');

        self::assertFalse($result->isValid());
        self::assertStringStartsWith('Invalid JSON', $result->violations[0]->message);
    }

    public function testRejectsAnotherVersionBeforeAnyOtherCheck(): void
    {
        $data = Data::complete();
        $data['meta']['version'] = 4;
        $data['hospitals'][0]['beds'] = 'many';
        $data['unknown'] = true;

        $result = $this->read($data);

        self::assertCount(1, $result->violations);
        self::assertSame('meta', $result->violations[0]->path);
        self::assertStringContainsString('expected format "ivena-reference-catalog" version 1 or 2 or 3, found format "ivena-reference-catalog" version 4', $result->violations[0]->message);
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('olderPackages')]
    public function testAnOlderPackageStaysReadableWithItsOriginalChecksum(array $data, bool $hasDistricts): void
    {
        /** @var NormalizerInterface $normalizer */
        $normalizer = self::getContainer()->get(NormalizerInterface::class);
        /** @var DenormalizerInterface $denormalizer */
        $denormalizer = self::getContainer()->get(DenormalizerInterface::class);
        $sections = $normalizer->normalize($denormalizer->denormalize($data, ReferenceCatalogPackage::class, 'json'), 'json');
        self::assertIsArray($sections);
        // The sections as the older format had them.
        unset($sections['meta'], $sections['assignments'][0]['aliases'], $sections['occasions'][0]['aliases'], $sections['infections'][0]['aliases']);
        if (!$hasDistricts) {
            unset($sections['districts']);
        }
        $data['meta']['checksum']['value'] = hash('sha256', json_encode($sections, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR));

        $result = $this->read($data);

        self::assertSame([], $result->violations);
        self::assertNotNull($result->package);
        self::assertTrue($result->package->meta->complete);
        self::assertSame($hasDistricts, [] !== $result->package->districts);
        self::assertSame([], $result->package->assignments[0]->aliases);
        self::assertSame([], $result->package->occasions[0]->aliases);
        self::assertSame([], $result->package->infections[0]->aliases);
    }

    /**
     * @return iterable<string, array{data: array<string, mixed>, hasDistricts: bool}>
     */
    public static function olderPackages(): iterable
    {
        yield 'version 1' => ['data' => Data::completeVersion1(), 'hasDistricts' => false];
        yield 'version 2' => ['data' => Data::completeVersion2(), 'hasDistricts' => true];
    }

    public function testAVersion1PackageCannotListDistricts(): void
    {
        $data = Data::completeVersion1();
        $data['meta']['types'][] = 'district';

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertSame('Format version 1 has no districts.', $messages['meta.types']);
    }

    public function testReportsADistrictWithAnotherStateKeyOrUnknownArea(): void
    {
        $data = Data::complete();
        $data['districts'][0]['state'] = '09';
        $data['districts'][1]['dispatch_area'] = '0192d6a1-0000-7000-8000-0000000000ff';

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertArrayHasKey('districts[0].state', $messages);
        self::assertArrayHasKey('districts[1].dispatch_area', $messages);
    }

    public function testRejectsAnotherFormat(): void
    {
        $data = Data::complete();
        $data['meta']['format'] = 'something-else';

        $result = $this->read($data);

        self::assertCount(1, $result->violations);
        self::assertStringContainsString('found format "something-else"', $result->violations[0]->message);
    }

    public function testCollectsTypeErrors(): void
    {
        $data = Data::complete();
        $data['hospitals'][0]['beds'] = 'many';
        $data['states'][0]['name'] = 5;

        $paths = $this->paths($this->read($data));

        self::assertContains('hospitals[0].beds', $paths);
        self::assertContains('states[0].name', $paths);
    }

    public function testRejectsUnknownFields(): void
    {
        $data = Data::complete();
        $data['hospitals'][0]['owner'] = 'someone';

        $result = $this->read($data);

        self::assertFalse($result->isValid());
        self::assertStringContainsString('owner', $result->violations[0]->message);
    }

    public function testReportsFieldRulesWithFilePaths(): void
    {
        $data = Data::complete();
        $data['states'][0]['id'] = 'not-a-uuid';
        $data['hospitals'][0]['size'] = 'Huge';
        $data['hospitals'][0]['address']['postal_code'] = '';
        $data['departments'][0]['aliases'][0]['classification'] = 'guess';
        $data['indications_normalized'][0]['code'] = '14';
        $data['indications_raw'][0]['review']['status'] = 'done';

        $paths = $this->paths($this->read($data));

        self::assertContains('states[0].id', $paths);
        self::assertContains('hospitals[0].size', $paths);
        self::assertContains('hospitals[0].address.postal_code', $paths);
        self::assertContains('departments[0].aliases[0].classification', $paths);
        self::assertContains('indications_normalized[0].code', $paths);
        self::assertContains('indications_raw[0].review.status', $paths);
    }

    public function testReportsDuplicateIdsAndNaturalKeys(): void
    {
        $data = Data::complete();
        $data['infections'][] = ['id' => Data::HOSPITAL, 'name' => 'mrsa'];
        $data['hospitals'][] = ['id' => Data::HOSPITAL] + $data['hospitals'][0];
        $data = Data::withCounts($data);

        $result = $this->read($this->sealed($data));
        $paths = $this->paths($result);

        self::assertContains('infections[1]', $paths, 'same name ignoring case');
        self::assertContains('hospitals[1].id', $paths);
        self::assertContains('hospitals[1]', $paths);
        self::assertNotContains('infections[1].id', $paths, 'ids only need to be unique within a section');
    }

    public function testReportsUnresolvedAndContradictoryReferences(): void
    {
        $unknown = '0192d6a1-0000-7000-8000-0000000000ff';
        $data = Data::complete();
        $data['dispatch_areas'][0]['state'] = $unknown;
        $data['indications_raw'][0]['target'] = $unknown;
        $data['indication_groups'][0]['members'] = [$unknown];
        $data['hospitals'][0]['area'] = Data::OTHER_AREA;

        $result = $this->read($this->sealed($data));
        $messages = $this->messagesByPath($result);

        self::assertArrayHasKey('dispatch_areas[0].state', $messages);
        self::assertArrayHasKey('indications_raw[0].target', $messages);
        self::assertArrayHasKey('indication_groups[0].members[0]', $messages);
        self::assertSame('Dispatch area belongs to another state than the hospital.', $messages['hospitals[0].area']);
    }

    public function testReportsAliasConflicts(): void
    {
        $data = Data::complete();
        $data['departments'][] = [
            'id' => '0192d6a1-0000-7000-8000-000000000022',
            'name' => 'Kardiologie',
            'aliases' => [
                ['name' => 'allgem. innere medizin', 'classification' => 'historical', 'source' => 'test'],
                ['name' => 'Kardiologie', 'classification' => 'historical', 'source' => 'test'],
                ['name' => 'Allgemeine Innere Medizin', 'classification' => 'historical', 'source' => 'test'],
            ],
        ];
        $data = Data::withCounts($data);

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertStringContainsString('already mapped', $messages['departments[1].aliases[0].name']);
        self::assertStringContainsString('repeats its canonical name', $messages['departments[1].aliases[1].name']);
        self::assertStringContainsString('collides with canonical name', $messages['departments[1].aliases[2].name']);
    }

    public function testReportsCountsTypesAndCompleteness(): void
    {
        $data = Data::complete();
        $data['meta']['counts']['hospital'] = 7;
        $data['meta']['types'] = array_values(array_diff($data['meta']['types'], ['infection']));
        unset($data['meta']['counts']['infection']);

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertArrayHasKey('infections', $messages);
        self::assertArrayHasKey('meta.counts', $messages);
        self::assertArrayHasKey('meta.complete', $messages);
    }

    public function testRejectsAJsonValueThatIsNoObject(): void
    {
        $result = $this->reader()->readJson('42');

        self::assertSame(['A package must be a JSON object.'], array_map(
            static fn (ReferenceCatalogViolation $violation): string => $violation->message,
            $result->violations,
        ));
    }

    public function testReportsCountsForUnlistedAndUnknownTypes(): void
    {
        $data = Data::complete();
        $data['meta']['types'] = array_values(array_diff($data['meta']['types'], ['infection']));
        $data['meta']['complete'] = false;
        unset($data['infections']);
        $data = Data::withCounts($data);
        $data['meta']['counts']['infection'] = 1;
        $data['meta']['counts']['nonsense'] = 1;

        $messages = array_map(
            static fn (ReferenceCatalogViolation $violation): string => $violation->message,
            $this->read($this->sealed($data))->violations,
        );

        self::assertContains('Count given for type "infection", which is not listed in meta.types.', $messages);
        self::assertContains('Unknown type "nonsense" in meta.counts.', $messages);
    }

    public function testRequiresCompleteWhenAllTypesAreListed(): void
    {
        $data = Data::complete();
        $data['meta']['complete'] = false;

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertSame('All types are listed, so meta.complete must be true.', $messages['meta.complete']);
    }

    public function testReportsHospitalStateAndAreaMissingFromThePackage(): void
    {
        $data = Data::complete();
        $data['hospitals'][0]['state'] = '0192d6a1-0000-7000-8000-0000000000fe';
        $data['hospitals'][0]['area'] = '0192d6a1-0000-7000-8000-0000000000fd';

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertStringContainsString('is not in the package', $messages['hospitals[0].state']);
        self::assertStringContainsString('is not in the package', $messages['hospitals[0].area']);
    }

    public function testReportsAliasesThatCrossAVariantBoundary(): void
    {
        $data = Data::complete();
        $data['departments'][0]['aliases'][] = ['name' => 'Innere Isolierstation', 'classification' => 'historical', 'source' => 'test'];

        $messages = $this->messagesByPath($this->read($this->sealed($data)));

        self::assertStringContainsString('cannot alias base department', $messages['departments[0].aliases[1].name']);
    }

    public function testReportsAChangedFileThroughTheChecksum(): void
    {
        $data = $this->sealed(Data::complete());
        $data['hospitals'][0]['beds'] = 801;

        $messages = $this->messagesByPath($this->read($data));

        self::assertSame(['meta.checksum.value'], array_keys($messages));
    }

    public function testPartialPackageLeavesReferencesToMissingTypesToTheImport(): void
    {
        $full = Data::complete();
        $data = [
            'meta' => ['types' => ['hospital'], 'complete' => false] + $full['meta'],
            'hospitals' => $full['hospitals'],
        ];
        $data = Data::withCounts($data);

        $result = $this->read($this->sealed($data));

        self::assertSame([], $result->violations);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function sealed(array $data): array
    {
        self::bootKernel();

        /** @var DenormalizerInterface $denormalizer */
        $denormalizer = self::getContainer()->get(DenormalizerInterface::class);
        /** @var ReferenceCatalogChecksum $checksum */
        $checksum = self::getContainer()->get(ReferenceCatalogChecksum::class);

        return Data::withChecksum($data, $denormalizer, $checksum);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function read(array $data): ReferenceCatalogReadResult
    {
        return $this->reader()->readJson(json_encode($data, \JSON_THROW_ON_ERROR));
    }

    private function reader(): ReferenceCatalogPackageReader
    {
        self::bootKernel();

        /** @var ReferenceCatalogPackageReader $reader */
        $reader = self::getContainer()->get(ReferenceCatalogPackageReader::class);

        return $reader;
    }

    /**
     * @return list<string>
     */
    private function paths(ReferenceCatalogReadResult $result): array
    {
        return array_map(static fn (ReferenceCatalogViolation $violation): string => $violation->path, $result->violations);
    }

    /**
     * @return array<string, string>
     */
    private function messagesByPath(ReferenceCatalogReadResult $result): array
    {
        $messages = [];
        foreach ($result->violations as $violation) {
            $messages[$violation->path] = $violation->message;
        }

        return $messages;
    }
}
