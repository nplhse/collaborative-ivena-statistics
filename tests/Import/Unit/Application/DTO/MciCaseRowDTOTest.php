<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Application\DTO;

use App\Import\Application\DTO\MciCaseRowDTO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

final class MciCaseRowDTOTest extends TestCase
{
    /**
     * #1980: like allocation rows, an arrival before the allocation time is no reason to reject an MCI row.
     */
    #[DataProvider('arrivalProvider')]
    public function testAnArrivalBeforeTheAllocationTimeIsAccepted(string $arrivalAt): void
    {
        $dto = new MciCaseRowDTO();
        $dto->dispatchArea = 'Test Area';
        $dto->hospital = 'Test Hospital';
        $dto->createdAt = '01.01.2025 10:00';
        $dto->arrivalAt = $arrivalAt;
        $dto->mciId = 'mci-1';
        $dto->mciTitle = 'MANV Test';

        $violations = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator()->validate($dto);

        self::assertCount(0, $violations, (string) $violations);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function arrivalProvider(): iterable
    {
        yield 'after the allocation time' => ['01.01.2025 10:30'];
        yield '5 minutes before' => ['01.01.2025 09:55'];
        yield '1 day before' => ['31.12.2024 10:00'];
    }
}
