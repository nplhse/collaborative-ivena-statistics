<?php

declare(strict_types=1);

namespace App\Tests\Import\Unit\Infrastructure\CaseId;

use App\Import\Infrastructure\CaseId\CaseIdHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CaseIdHasherTest extends TestCase
{
    private CaseIdHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new CaseIdHasher('$ecretf0rt3st');
    }

    #[DataProvider('inputsWithoutDigits')]
    public function testHashFromReturnsNullForInputWithoutDigits(?string $input): void
    {
        $hash = $this->hasher->hashFrom($input);

        self::assertNull($hash);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function inputsWithoutDigits(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'only spaces' => ['   '];
        yield 'only letters' => ['abc'];
    }

    #[DataProvider('normalizeProvider')]
    public function testNormalizeKeepsDigitsOnly(?string $input, ?string $expected): void
    {
        $normalized = $this->hasher->normalize($input);

        self::assertSame($expected, $normalized);
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function normalizeProvider(): iterable
    {
        yield 'digits only' => ['123456', '123456'];
        yield 'leading zeros' => ['00123', '00123'];
        yield 'non digits stripped' => ['ENR-12-34', '1234'];
        yield 'empty after strip' => ['---', null];
    }

    /**
     * The same digits always give the same hash, whatever separators surround them.
     */
    #[DataProvider('spellingsOf123456')]
    public function testHashFromIsTheRawHmacOfTheDigitsWithTheKey(string $input): void
    {
        $hash = $this->hasher->hashFrom($input);

        self::assertSame(hash_hmac('sha256', '123456', '$ecretf0rt3st', true), $hash);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function spellingsOf123456(): iterable
    {
        yield 'digits only' => ['123456'];
        yield 'with dashes' => ['ENR-123-456'];
        yield 'with space and dash' => ['ENR 123-456'];
    }

    public function testHashFromReturnsThirtyTwoRawBytes(): void
    {
        $hash = $this->hasher->hashFrom('42');

        self::assertNotNull($hash);
        self::assertSame(32, strlen($hash));
    }

    public function testDifferentKeysProduceDifferentHashes(): void
    {
        $otherHasher = new CaseIdHasher('another-key');

        self::assertNotSame(
            $this->hasher->hashFrom('123456'),
            $otherHasher->hashFrom('123456'),
        );
    }
}
