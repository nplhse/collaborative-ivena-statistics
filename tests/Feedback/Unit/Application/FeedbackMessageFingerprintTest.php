<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Application;

use App\Feedback\Application\FeedbackMessageFingerprint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeedbackMessageFingerprintTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function variantsOfOneMessage(): iterable
    {
        yield 'with a link' => ['Read the news and earn $50,000 per month https://telegra.ph/a-1'];
        yield 'other case, digits, spacing and link' => ["READ  the news and earn \$70,000\nper month www.example.test/b"];
    }

    #[DataProvider('variantsOfOneMessage')]
    public function testFingerprintIgnoresCaseLinksDigitsAndSpacing(string $message): void
    {
        $fingerprint = FeedbackMessageFingerprint::fromMessage($message);

        self::assertSame(hash('sha256', 'read the news and earn $ , per month'), $fingerprint);
    }

    public function testDifferentWordsGiveDifferentFingerprints(): void
    {
        self::assertNotSame(
            FeedbackMessageFingerprint::fromMessage('Hola, quería saber tu precio.'),
            FeedbackMessageFingerprint::fromMessage('Hej, jeg ønskede at kende din pris.'),
        );
    }

    public function testNothingLeftGivesNoFingerprint(): void
    {
        self::assertNull(FeedbackMessageFingerprint::fromMessage('https://example.test 123 456'));
    }
}
