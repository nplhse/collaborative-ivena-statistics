<?php

declare(strict_types=1);

namespace App\Import\Application\Factory;

use App\Import\Application\Contracts\RejectWriterInterface;
use App\Import\Application\Contracts\RowReaderInterface;
use App\Import\Application\Service\ClosureImporter;
use App\Import\Application\Service\ClosureRowProcessor;
use App\Import\Application\ShortName\ShortNameRowCheck;
use App\Import\Infrastructure\Adapter\DoctrineClosureIntervalPersister;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class ClosureImporterFactory
{
    public function __construct(
        private ClosureRowProcessor $processor,
        private DoctrineClosureIntervalPersister $persister,
        #[Target('import')]
        private LoggerInterface $importLogger,
    ) {
    }

    public function create(RowReaderInterface $reader, RejectWriterInterface $rejectWriter, ShortNameRowCheck $shortNames): ClosureImporter
    {
        return new ClosureImporter(
            reader: $reader,
            processor: $this->processor,
            persister: $this->persister,
            rejectWriter: $rejectWriter,
            logger: $this->importLogger,
            shortNames: $shortNames,
        );
    }
}
