<?php

declare(strict_types=1);

namespace App\Tests\User\Unit\Domain\Validator;

use App\User\Domain\Validator\UserUsernameConstraints;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

final class UserUsernameConstraintsTest extends TestCase
{
    public function testForUsernameUsesPolicyConstants(): void
    {
        $constraints = UserUsernameConstraints::forUsername();

        self::assertCount(5, $constraints);
        self::assertInstanceOf(NotBlank::class, $constraints[0]);
        self::assertInstanceOf(Length::class, $constraints[1]);
        self::assertSame(UserUsernameConstraints::MIN_LENGTH, $constraints[1]->min);
        self::assertSame(UserUsernameConstraints::MAX_LENGTH, $constraints[1]->max);
        self::assertInstanceOf(Regex::class, $constraints[2]);
        self::assertSame(UserUsernameConstraints::PATTERN, $constraints[2]->pattern);
        self::assertSame('validation.username.format', $constraints[2]->message);
        self::assertInstanceOf(Regex::class, $constraints[3]);
        self::assertSame(UserUsernameConstraints::DIGITS_ONLY_PATTERN, $constraints[3]->pattern);
        self::assertFalse($constraints[3]->match);
        self::assertSame('validation.username.digits_only', $constraints[3]->message);
        self::assertInstanceOf(Regex::class, $constraints[4]);
        self::assertSame(UserUsernameConstraints::RESERVED_PREFIX_PATTERN, $constraints[4]->pattern);
        self::assertFalse($constraints[4]->match);
        self::assertSame('validation.username.reserved', $constraints[4]->message);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function trimCases(): iterable
    {
        yield 'spaces at the edges' => ['  Müller  ', 'Müller'];
        yield 'non-breaking spaces at the edges' => ["\u{00A0}user\u{00A0}", 'user'];
        yield 'inner space stays' => [' John Doe ', 'John Doe'];
    }

    #[DataProvider('trimCases')]
    public function testTrimRemovesUnicodeWhitespaceAtEdges(string $input, string $expected): void
    {
        $trimmed = UserUsernameConstraints::trim($input);

        self::assertSame($expected, $trimmed);
    }
}
