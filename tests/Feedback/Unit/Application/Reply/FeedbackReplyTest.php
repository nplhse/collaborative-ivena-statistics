<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Application\Reply;

use App\Feedback\Application\Reply\FeedbackReply;
use PHPUnit\Framework\TestCase;

final class FeedbackReplyTest extends TestCase
{
    public function testThePlainTextQuotesEveryLineOfTheMessage(): void
    {
        $reply = $this->reply("Grüße\n\nZeile 2");

        self::assertSame("H\n\n> Grüße\n>\n> Zeile 2\n\nC", $reply->plainText());
    }

    public function testTheMailLinkCarriesRecipientSubjectAndTheTextBelowEmptyLines(): void
    {
        $reply = new FeedbackReply('anna+feedback@example.test', 'de', 'Re: Ihr Feedback (#42, 08.12.2026)', ['H'], "Grüße\nä", ['C']);

        self::assertSame(
            'mailto:anna%2Bfeedback@example.test'
            .'?subject=Re%3A%20Ihr%20Feedback%20%28%2342%2C%2008.12.2026%29'
            // three empty lines for the answer, header, the quote in UTF-8 with CRLF line breaks, closing
            .'&body=%0D%0A%0D%0A%0D%0AH%0D%0A%0D%0A%3E%20Gr%C3%BC%C3%9Fe%0D%0A%3E%20%C3%A4%0D%0A%0D%0AC',
            $reply->mailtoUrl(),
        );
        self::assertTrue($reply->mailtoCarriesText());
    }

    public function testALinkOfExactlyTheSafeLengthKeepsTheText(): void
    {
        // "mailto:a@example.test?subject=S&body=" (37) + three line breaks (18) + "H" (1) + empty line (12)
        // + "%3E%20" (6) + message + empty line (12) + "C" (1) = 87 + message length
        $atLimit = $this->reply(str_repeat('x', 1913));
        $overLimit = $this->reply(str_repeat('x', 1914));

        self::assertSame([2000, true], [\strlen((string) $atLimit->fullMailtoUrl()), $atLimit->mailtoCarriesText()]);
        self::assertSame([2001, false], [\strlen((string) $overLimit->fullMailtoUrl()), $overLimit->mailtoCarriesText()]);
        self::assertSame('mailto:a@example.test?subject=S', $overLimit->mailtoUrl(), 'above the limit: recipient and subject only');
    }

    public function testALongMessageWithUmlautsFallsBackToRecipientAndSubjectButStaysComplete(): void
    {
        $message = self::longMessage();
        $reply = $this->reply($message);

        self::assertSame(4000, mb_strlen($message));
        self::assertFalse($reply->mailtoCarriesText());
        self::assertSame('mailto:a@example.test?subject=S', $reply->mailtoUrl());
        self::assertSame($message, $reply->message);
        self::assertStringContainsString('> '.str_replace("\n", "\n> ", $message), $reply->plainText(), 'every line is quoted, nothing is cut');
    }

    public function testWithoutARecipientThereIsNoMailLink(): void
    {
        $reply = new FeedbackReply(null, 'en', 'S', ['H'], 'short', ['C']);

        self::assertSame([null, null, null, false], [$reply->recipient, $reply->mailtoUrl(), $reply->fullMailtoUrl(), $reply->mailtoCarriesText()]);
        self::assertSame("H\n\n> short\n\nC", $reply->plainText(), 'the text can still be copied');
    }

    /** 4,000 characters: 160 lines of 24 characters with umlauts, 159 line breaks and a final "!". */
    public static function longMessage(): string
    {
        return implode("\n", array_fill(0, 160, 'Zeile mit Ümläuten äöüß.')).'!';
    }

    private function reply(string $message): FeedbackReply
    {
        return new FeedbackReply('a@example.test', 'en', 'S', ['H'], $message, ['C']);
    }
}
