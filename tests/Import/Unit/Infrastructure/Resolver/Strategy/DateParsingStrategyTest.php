<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\MciCase;
use App\Import\Application\DTO\MciCaseRowDTO;
use App\Import\Application\Exception\InvalidDateException;
use App\Import\Infrastructure\Resolver\Strategy\DateParsingStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DateParsingStrategyTest extends TestCase
{
    public function testSetsCreationAndArrivalTime(): void
    {
        $entity = new MciCase();

        new DateParsingStrategy()->apply($entity, $this->dto('15.03.2026 10:05', '15.03.2026 10:40'));

        self::assertSame(
            ['2026-03-15 10:05', '2026-03-15 10:40'],
            [$entity->getCreatedAt()?->format('Y-m-d H:i'), $entity->getArrivalAt()?->format('Y-m-d H:i')],
        );
    }

    #[DataProvider('invalidDateProvider')]
    public function testRejectsAMissingOrUnparsableDate(?string $createdAt, ?string $arrivalAt, string $field, ?string $value): void
    {
        $strategy = new DateParsingStrategy();

        $exception = null;
        try {
            $strategy->apply(new MciCase(), $this->dto($createdAt, $arrivalAt));
        } catch (InvalidDateException $caught) {
            $exception = $caught;
        }

        self::assertSame([$field, $value, 'INVALID_DATE'], [$exception?->getField(), $exception?->getValue(), $exception?->getCodeStr()]);
    }

    /**
     * @return iterable<string, array{?string, ?string, string, ?string}>
     */
    public static function invalidDateProvider(): iterable
    {
        yield 'creation time missing' => [null, '15.03.2026 10:40', 'createdAt', null];
        yield 'creation time empty' => ['', '15.03.2026 10:40', 'createdAt', ''];
        yield 'arrival time missing' => ['15.03.2026 10:05', null, 'arrivalAt', null];
        yield 'arrival time empty' => ['15.03.2026 10:05', '', 'arrivalAt', ''];
        yield 'creation time unparsable' => ['gestern', '15.03.2026 10:40', 'createdAt', 'gestern'];
        yield 'arrival time unparsable' => ['15.03.2026 10:05', '99.99.2026 25:61', 'arrivalAt', '99.99.2026 25:61'];
    }

    private function dto(?string $createdAt, ?string $arrivalAt): MciCaseRowDTO
    {
        $dto = new MciCaseRowDTO();
        $dto->createdAt = $createdAt;
        $dto->arrivalAt = $arrivalAt;

        return $dto;
    }
}
