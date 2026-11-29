<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Unit\Domain\Entity;

use App\Allocation\Domain\Entity\Hospital;
use App\Encounter\Domain\Entity\EncounterKeyState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Which check values a key state treats as retired. The Doctrine mapping is tested in
 * tests/Encounter/Integration/Domain/Entity/EncounterKeyStateTest.
 */
final class EncounterKeyStateTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function checkValues(): iterable
    {
        yield 'retired value of an earlier generation' => [str_repeat('a', 64), true];
        yield 'active value of the current generation' => [str_repeat('b', 64), false];
        yield 'value never seen' => [str_repeat('c', 64), false];
    }

    #[DataProvider('checkValues')]
    public function testOnlyCheckValuesOfEarlierGenerationsAreRetired(string $checkValue, bool $retired): void
    {
        $state = $this->stateAfterAKeyChange(active: str_repeat('b', 64), retired: [str_repeat('a', 64)]);

        $isRetired = $state->isRetired($checkValue);

        self::assertSame($retired, $isRetired);
    }

    public function testANewStateHasNoRetiredValue(): void
    {
        $state = new EncounterKeyState(new Hospital());

        $isRetired = $state->isRetired(str_repeat('a', 64));

        self::assertFalse($isRetired);
    }

    /**
     * The check values are only written through SQL (import registration, key change), so the state is hydrated
     * here the way Doctrine does it.
     *
     * @param list<string> $retired
     */
    private function stateAfterAKeyChange(string $active, array $retired): EncounterKeyState
    {
        $state = new EncounterKeyState(new Hospital());
        new \ReflectionProperty(EncounterKeyState::class, 'activeCheckValue')->setValue($state, $active);
        new \ReflectionProperty(EncounterKeyState::class, 'retiredCheckValues')->setValue($state, $retired);

        return $state;
    }
}
