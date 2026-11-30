<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\Resolver\Strategy;

use App\Allocation\Domain\Entity\Allocation;
use App\Allocation\Domain\Entity\MciCase;
use App\Allocation\Domain\Enum\AllocationGender;
use App\Allocation\Domain\Enum\AllocationTransportType;
use App\Allocation\Domain\Enum\AllocationUrgency;
use App\Import\Application\DTO\AllocationRowDTO;
use App\Import\Application\DTO\MciCaseRowDTO;
use App\Import\Application\Exception\InvalidEnumException;
use App\Import\Infrastructure\Resolver\Strategy\EnumMappingStrategy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnumMappingStrategyTest extends TestCase
{
    public function testSetsGenderTransportTypeAndUrgency(): void
    {
        $entity = new Allocation();

        new EnumMappingStrategy()->apply($entity, $this->allocationDto('F', 'A', 2), genderOptional: false, urgencyOptional: false);

        self::assertSame(
            [AllocationGender::FEMALE, AllocationTransportType::AIR, AllocationUrgency::INPATIENT],
            [$entity->getGender(), $entity->getTransportType(), $entity->getUrgency()],
        );
    }

    public function testLeavesTheTransportTypeUnsetWhenTheRowHasNone(): void
    {
        $entity = new Allocation();

        new EnumMappingStrategy()->apply($entity, $this->allocationDto('M', null, 1), genderOptional: false, urgencyOptional: false);

        self::assertNull($entity->getTransportType());
    }

    public function testLeavesOptionalGenderAndUrgencyUnsetForMciCases(): void
    {
        $entity = new MciCase();
        $dto = new MciCaseRowDTO();
        $dto->transportType = 'G';

        new EnumMappingStrategy()->apply($entity, $dto, genderOptional: true, urgencyOptional: true);

        self::assertSame(
            [null, AllocationTransportType::GROUND, null],
            [$entity->getGender(), $entity->getTransportType(), $entity->getUrgency()],
        );
    }

    #[DataProvider('invalidEnumProvider')]
    public function testRejectsAMissingOrUnknownEnumValue(?string $gender, ?string $transportType, ?int $urgency, string $field, ?string $value): void
    {
        $strategy = new EnumMappingStrategy();

        $exception = null;
        try {
            $strategy->apply(new Allocation(), $this->allocationDto($gender, $transportType, $urgency), genderOptional: false, urgencyOptional: false);
        } catch (InvalidEnumException $caught) {
            $exception = $caught;
        }

        self::assertSame([$field, $value, 'INVALID_ENUM'], [$exception?->getField(), $exception?->getValue(), $exception?->getCodeStr()]);
    }

    /**
     * @return iterable<string, array{?string, ?string, ?int, string, ?string}>
     */
    public static function invalidEnumProvider(): iterable
    {
        yield 'required gender missing' => [null, 'G', 1, 'gender', null];
        yield 'unknown gender' => ['D', 'G', 1, 'gender', 'D'];
        yield 'unknown transport type' => ['M', 'Boden', 1, 'transportType', 'Boden'];
        yield 'unknown urgency' => ['M', 'G', 4, 'urgency', '4'];
    }

    public function testRejectsAMissingRequiredUrgency(): void
    {
        $strategy = new EnumMappingStrategy();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Urgency must be integer after validation');

        $strategy->apply(new Allocation(), $this->allocationDto('M', 'G', null), genderOptional: false, urgencyOptional: false);
    }

    /**
     * The DTO types rule this out; the strategy guards against untyped row objects.
     */
    #[DataProvider('nonIntegerUrgencyProvider')]
    public function testRejectsANonIntegerUrgency(bool $urgencyOptional, string $message): void
    {
        $dto = new \stdClass();
        $dto->gender = 'M';
        $dto->transportType = null;
        $dto->urgency = '1';
        $strategy = new EnumMappingStrategy();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage($message);

        $strategy->apply(new MciCase(), $dto, genderOptional: true, urgencyOptional: $urgencyOptional);
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function nonIntegerUrgencyProvider(): iterable
    {
        yield 'optional urgency' => [true, 'urgency must be integer after validation'];
        yield 'required urgency' => [false, 'Urgency must be integer after validation'];
    }

    private function allocationDto(?string $gender, ?string $transportType, ?int $urgency): AllocationRowDTO
    {
        $dto = new AllocationRowDTO();
        $dto->gender = $gender;
        $dto->transportType = $transportType;
        $dto->urgency = $urgency;

        return $dto;
    }
}
