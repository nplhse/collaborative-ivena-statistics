<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Analysis;

use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Application\Analysis\DTO\RejectAnalysisGroup;
use App\Import\Application\Analysis\ImportRejectAnalysisService;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Three rejects of one import: two with the same unknown speciality "Innere Medizin" (one group of 2) and one with
 * an empty creation date (one group of 1).
 */
final class ImportRejectAnalysisServiceTest extends DatabaseKernelTestCase
{
    private const string REF_MESSAGE = 'REF_NOT_FOUND | Reference not found for "speciality" | field=speciality | value="Innere Medizin"';
    private const string BLANK_MESSAGE = 'createdAt: This value should not be blank.';

    private ImportRejectAnalysisService $service;

    #[\Override]
    protected function setUp(): void
    {
        $this->service = self::getContainer()->get(ImportRejectAnalysisService::class);
    }

    public function testCountsAllRejectsAndGroupsThemByFieldValueAndReasonLargestFirst(): void
    {
        $this->seedThreeRejects();

        $result = $this->service->analyze();

        self::assertSame(3, $result->totalRejects);
        self::assertSame(
            [[2, 'speciality', 'Innere Medizin'], [1, 'createdAt', '(empty)']],
            $this->summary($result->groups),
        );
    }

    public function testGroupsNameTheFirstRejectAsExampleWithoutItsRawRow(): void
    {
        $this->seedThreeRejects();

        $result = $this->service->analyze();

        self::assertSame('var/imports/sample.csv', $result->groups[0]->exampleFile);
        self::assertSame('10', $result->groups[0]->exampleLine);
        self::assertSame('', $result->groups[0]->exampleRawRow);
    }

    public function testMinCountDropsSmallerGroupsButKeepsTheTotal(): void
    {
        $this->seedThreeRejects();

        $result = $this->service->analyze(minCount: 2);

        self::assertSame(3, $result->totalRejects);
        self::assertSame([[2, 'speciality', 'Innere Medizin']], $this->summary($result->groups));
    }

    public function testLimitKeepsTheLargestGroups(): void
    {
        $this->seedThreeRejects();

        $result = $this->service->analyze(limit: 1);

        self::assertSame([[2, 'speciality', 'Innere Medizin']], $this->summary($result->groups));
    }

    public function testIncludeExamplesAddsTheRawRowOfTheExample(): void
    {
        $import = $this->import('var/imports/with-examples.csv');
        $this->persistReject($import, 'Unable to detect a supported row type.', ['fachgebiet' => 'Test'], 5);

        $result = $this->service->analyze(includeExamples: true);

        self::assertSame('{"fachgebiet":"Test"}', $result->groups[0]->exampleRawRow);
        self::assertSame('var/imports/with-examples.csv', $result->groups[0]->exampleFile);
    }

    private function seedThreeRejects(): void
    {
        $import = $this->import('var/imports/sample.csv');
        $this->persistReject($import, self::REF_MESSAGE, ['fachgebiet' => 'Innere Medizin'], 10);
        $this->persistReject($import, self::REF_MESSAGE, ['fachgebiet' => 'Innere Medizin'], 11);
        $this->persistReject($import, self::BLANK_MESSAGE, ['datum_erstellungsdatum' => ''], 12);
    }

    private function import(string $filePath): Import
    {
        $state = StateFactory::createOne();

        return ImportFactory::createOne([
            'hospital' => HospitalFactory::createOne(['state' => $state, 'dispatchArea' => DispatchAreaFactory::createOne(['state' => $state])]),
            'createdBy' => UserFactory::createOne(),
            'filePath' => $filePath,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function persistReject(Import $import, string $message, array $row, int $lineNumber): void
    {
        $reject = new ImportReject();
        $reject->setImport($import);
        $reject->setMessages([$message]);
        $reject->setRow($row);
        $reject->setLineNumber($lineNumber);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($reject);
        $em->flush();
    }

    /**
     * @param list<RejectAnalysisGroup> $groups
     *
     * @return list<array{int, string, string}> count, field and rejected value per group
     */
    private function summary(array $groups): array
    {
        return array_map(static fn (RejectAnalysisGroup $group): array => [$group->count, $group->field, $group->rejectedValue], $groups);
    }
}
