<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Infrastructure\Adapter;

use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Service\ImportRunCommitGuard;
use App\Import\Domain\Entity\Import;
use App\Import\Domain\Entity\ImportReject;
use App\Import\Infrastructure\Adapter\DoctrineRejectWriter;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Import\Infrastructure\ReadOnlyAssociationReferencer;
use App\Tests\Import\Contract\RejectWriterContract;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Attribute\ResetDatabase;
use Zenstruck\Foundry\Test\Factories;

#[ResetDatabase]
final class DoctrineRejectWriterTest extends KernelTestCase
{
    use RejectWriterContract;

    use Factories;

    private EntityManagerInterface $em;

    private DoctrineRejectWriter $writer;

    private ?Import $import = null;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->writer = new DoctrineRejectWriter($this->em, new ReadOnlyAssociationReferencer($this->em), new ImportRunCommitGuard());
    }

    public function testARejectBelongsToTheStartedImport(): void
    {
        $import = $this->import();
        $this->writer->start($import);

        $this->writer->write(['age' => 'not-a-number'], ['age: Invalid age'], 3);
        $this->writer->close();

        $this->em->clear();
        $reject = $this->em->getRepository(ImportReject::class)->findOneBy([]);
        self::assertSame($import->getId(), $reject?->getImport()?->getId());
    }

    public function testHasNoPath(): void
    {
        $this->writer->start($this->import());

        self::assertNull($this->writer->getPath());
    }

    public function testTypeIsDb(): void
    {
        $type = $this->writer->getType();

        self::assertSame('db', $type);
    }

    public function testWriteBeforeStartThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Reject writer not started. Call start() before write().');

        $this->writer->write(['age' => 'not-a-number'], ['age: Invalid age'], 1);
    }

    public function testStartWithUnpersistedImportThrowsLogicException(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessageIsOrContains('Import has no id assigned yet.');

        $this->writer->start(new Import());
    }

    #[\Override]
    protected function writer(): RejectWriterInterface
    {
        return $this->writer;
    }

    #[\Override]
    protected function import(): Import
    {
        return $this->import ??= ImportFactory::createOne(['hospital' => HospitalFactory::createOne()]);
    }

    #[\Override]
    protected function writtenRejects(): array
    {
        $this->em->clear();
        $rejects = $this->em->getRepository(ImportReject::class)->findBy(['import' => $this->import()->getId()], ['id' => 'ASC']);

        return array_map(
            static fn (ImportReject $reject): array => [
                'line' => $reject->getLineNumber(),
                'messages' => array_values($reject->getMessages()),
                'row' => $reject->getRow(),
            ],
            $rejects,
        );
    }
}
