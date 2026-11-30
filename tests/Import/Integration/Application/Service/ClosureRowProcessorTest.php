<?php

declare(strict_types=1);

namespace App\Tests\Import\Integration\Application\Service;

use App\Import\Application\Exception\RowRejectException;
use App\Import\Application\Mapping\ClosureHospitalProfile;
use App\Import\Application\Service\ClosureRowProcessor;
use App\Import\Domain\Entity\Import;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ClosureRowProcessorTest extends KernelTestCase
{
    public function testBlankRowIsRejectedBeforeItIsStored(): void
    {
        $processor = self::getContainer()->get(ClosureRowProcessor::class);
        $profile = new ClosureHospitalProfile(
            selectedHospitalId: 1,
            selectedDisplayName: 'Klinikum Beispiel',
            selectedNormalizedName: 'klinikum beispiel',
            multiple: false,
            distinctDisplays: [],
            normalizedShortNames: [],
            hospitalIdsByNormalizedName: [],
            catalogDisplayByNormalized: [],
            differingFileLabel: null,
        );

        // RowRejectException uses its first message as the exception message.
        $this->expectException(RowRejectException::class);
        $this->expectExceptionMessage('hospitalShortName');

        $processor->process([], new Import(), $profile);
    }
}
