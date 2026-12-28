<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\ReferenceCatalog;

use App\Allocation\Domain\Entity\DepartmentAlias;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\ReferenceCatalog\ReferenceCatalogFromRejectsProposer;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The proposer reads the stored rejects (ImportRejectRepository) and the reference catalog from the database. Every
 * test names its catalog entries; the dispatch area of the test hospital is "Testleitstelle".
 */
final class ReferenceCatalogFromRejectsProposerTest extends DatabaseKernelTestCase
{
    private const string NOT_BLANK = 'createdAt: This value should not be blank.';

    protected function setUp(): void
    {
        self::bootKernel();
        UserFactory::createOne();
    }

    public function testProposesARejectedDispatchAreaUnderItsNormalizedName(): void
    {
        $import = $this->import('var/imports/goettingen.csv');
        $this->reject($import, 'REF_NOT_FOUND | field=dispatchArea | value="_Kommunale Regionalleitstelle Göttingen"', [
            'zuweisung_durch' => '_Kommunale Regionalleitstelle Göttingen',
        ]);

        $result = $this->proposer()->propose();

        self::assertSame([
            ['type' => 'dispatch-area', 'value' => 'Göttingen', 'count' => 1, 'exampleFile' => 'var/imports/goettingen.csv'],
        ], $result->entries);
    }

    public function testProposesUnknownReferenceValuesAndTheSoftFieldsOfTheRow(): void
    {
        $import = $this->import();
        $this->reject($import, 'REF_NOT_FOUND | field=speciality | value="ECMO-Therapie"', [
            'fachgebiet' => 'ECMO-Therapie',
            'anlass' => 'aus Klinik',
            'ansteckungsfaehig' => 'MRSA',
            'sekundaeranlass' => 'Verlegung KH',
        ]);
        $this->reject($import, 'REF_NOT_FOUND | field=assignment | value="NAW"', ['grund' => 'NAW']);

        $result = $this->proposer()->propose();

        // All counts are 1, so the entries are sorted by type.
        self::assertSame([
            ['assignment', 'NAW'],
            ['infection', 'MRSA'],
            ['occasion', 'aus Klinik'],
            ['secondary-transport', 'Verlegung KH'],
            ['speciality', 'ECMO-Therapie'],
        ], $this->typesAndValues($result->entries));
    }

    /**
     * @param array<string, string> $row
     */
    #[DataProvider('junkProvider')]
    public function testDropsJunkValues(string $message, array $row, int $expectedJunk): void
    {
        $this->reject($this->import(), $message, $row);

        $result = $this->proposer()->propose();

        self::assertSame([], $result->entries);
        self::assertSame($expectedJunk, $result->droppedAsJunk);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, int}>
     */
    public static function junkProvider(): iterable
    {
        yield 'a URL' => [self::NOT_BLANK, ['sekundaeranlass' => 'https://smed.health/#/'], 1];
        yield 'an infection value meaning none' => [self::NOT_BLANK, ['ansteckungsfaehig' => 'Keine'], 1];
        yield 'the short form for not infectious' => [self::NOT_BLANK, ['ansteckungsfaehig' => 'I-'], 1];
        yield 'a denied occasion' => [self::NOT_BLANK, ['anlass' => 'Erhängen'], 1];
        yield 'mojibake in the message and the row' => ['REF_NOT_FOUND | field=occasion | value="Anlass Ã¤"', ['anlass' => 'Anlass Ã¤'], 2];
        yield 'a dispatch area of underscores only' => ['REF_NOT_FOUND | field=dispatchArea | value="___"', ['zuweisung_durch' => '___'], 1];
    }

    public function testDropsValuesWithAKnownNameAfterNormalizingAndRepairingThem(): void
    {
        DispatchAreaFactory::createOne(['name' => 'Frankfurt', 'state' => StateFactory::createOne()]);
        OccasionFactory::createOne(['name' => 'Häuslicher Einsatz']);
        OccasionFactory::createOne(['name' => 'Öffentlicher Raum']);
        $import = $this->import();
        $this->reject($import, 'REF_NOT_FOUND | field=dispatchArea | value="Leitstelle Frankfurt"', ['zuweisung_durch' => 'Leitstelle Frankfurt']);
        // CP850 mojibake of "ä" and "Ö", once in the message and once in the row each.
        $this->reject($import, "REF_NOT_FOUND | field=occasion | value=\"H\u{0084}uslicher Einsatz\"", ['anlass' => "H\u{0084}uslicher Einsatz"]);
        $this->reject($import, "REF_NOT_FOUND | field=occasion | value=\"\u{0099}ffentlicher Raum\"", ['anlass' => "\u{0099}ffentlicher Raum"]);

        $result = $this->proposer()->propose();

        self::assertSame([], $result->entries);
        self::assertSame(5, $result->droppedAsKnown);
        self::assertSame(0, $result->droppedAsJunk);
    }

    public function testDropsDepartmentsKnownByAnAlias(): void
    {
        $department = DepartmentFactory::createOne(['name' => 'Geburtshilfe']);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new DepartmentAlias($department, 'Geburtszentrum B', 'historical', 'local-catalog'));
        $entityManager->flush();
        $this->reject($this->import(), 'REF_NOT_FOUND | field=department | value="Geburtszentrum B"', ['fachbereich' => 'Geburtszentrum B']);

        $result = $this->proposer()->propose();

        self::assertSame([], $result->entries);
        self::assertSame(1, $result->droppedAsKnown);
    }

    public function testProposesUnknownInfectionsAndSecondaryTransportsAndIgnoresFieldsWithoutACatalog(): void
    {
        $import = $this->import();
        $this->reject($import, 'REF_NOT_FOUND | field=infection | value="VRE"', []);
        $this->reject($import, 'REF_NOT_FOUND | field=secondaryTransport | value="Verlegung Reha"', []);
        $this->reject($import, 'REF_NOT_FOUND | field=gender | value="X"', []);

        $result = $this->proposer()->propose();

        self::assertSame([['infection', 'VRE'], ['secondary-transport', 'Verlegung Reha']], $this->typesAndValues($result->entries));
    }

    public function testIgnoresRejectsWithoutACatalogValue(): void
    {
        $import = $this->import();
        $this->reject($import, 'REF_NOT_FOUND | field=hospital | value="Whatever"', []);
        $this->reject($import, 'REF_NOT_FOUND | field=department | value="(empty)"', []);
        $this->reject($import, self::NOT_BLANK, ['anlass' => '']);

        $result = $this->proposer()->propose();

        self::assertSame(3, $result->rejectRowsScanned);
        self::assertSame([], $result->entries);
        self::assertSame([], $result->importIds);
        self::assertSame([0, 0], [$result->droppedAsJunk, $result->droppedAsKnown]);
    }

    public function testMinCountLeavesOutRarerValues(): void
    {
        $import = $this->import();
        $this->reject($import, 'REF_NOT_FOUND | field=dispatchArea | value="Göttingen"', ['zuweisung_durch' => 'Göttingen']);
        $this->reject($import, 'REF_NOT_FOUND | field=dispatchArea | value="Göttingen"', ['zuweisung_durch' => 'Göttingen']);
        $this->reject($import, 'REF_NOT_FOUND | field=speciality | value="ECMO-Therapie"', ['fachgebiet' => 'ECMO-Therapie']);

        $result = $this->proposer()->propose(minCount: 2);

        self::assertSame([['dispatch-area', 'Göttingen']], $this->typesAndValues($result->entries));
        self::assertSame(2, $result->entries[0]['count']);
    }

    public function testListsTheImportsWithAProposalInIdOrder(): void
    {
        $first = $this->import();
        $withJunkOnly = $this->import();
        $second = $this->import();
        $this->reject($second, 'REF_NOT_FOUND | field=assignment | value="NAW"', ['grund' => 'NAW']);
        $this->reject($withJunkOnly, self::NOT_BLANK, ['ansteckungsfaehig' => 'Keine']);
        $this->reject($first, 'REF_NOT_FOUND | field=speciality | value="ECMO-Therapie"', ['fachgebiet' => 'ECMO-Therapie']);

        $result = $this->proposer()->propose();

        self::assertSame([$first->getId(), $second->getId()], $result->importIds);
    }

    private function proposer(): ReferenceCatalogFromRejectsProposer
    {
        return self::getContainer()->get(ReferenceCatalogFromRejectsProposer::class);
    }

    private function import(string $filePath = 'var/imports/import.csv'): Import
    {
        $state = StateFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne([
                'state' => $state,
                'dispatchArea' => DispatchAreaFactory::createOne(['name' => 'Testleitstelle', 'state' => $state]),
            ]),
            'filePath' => $filePath,
        ]);
    }

    /**
     * @param array<string, string> $row
     */
    private function reject(Import $import, string $message, array $row): void
    {
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setLineNumber(2);
        $reject->setMessages([$message]);
        $reject->setRow($row);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($reject);
        $entityManager->flush();
    }

    /**
     * @param list<array{type: string, value: string, count: int, exampleFile: string}> $entries
     *
     * @return list<array{string, string}>
     */
    private function typesAndValues(array $entries): array
    {
        return array_map(static fn (array $entry): array => [$entry['type'], $entry['value']], $entries);
    }
}
