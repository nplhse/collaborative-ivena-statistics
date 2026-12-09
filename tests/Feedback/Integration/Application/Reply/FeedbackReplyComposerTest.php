<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Integration\Application\Reply;

use App\Feedback\Application\Reply\FeedbackReplyComposer;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\User\Domain\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Subject and text of the prepared reply with fixed values (#2395), translated by the application's catalogues.
 */
final class FeedbackReplyComposerTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    public function testAGermanUserGetsAGermanReplyWithTheCompleteMessage(): void
    {
        $feedback = $this->feedback(user: $this->user('anna@example.test', 'de'), message: "Die Grafik ist leer.\r\nBitte prüfen.");

        $reply = $this->composer()->compose($feedback);

        self::assertNotNull($reply);
        self::assertSame(
            ['anna@example.test', 'de', 'Re: Ihr Feedback zu COIS (#42, 08.12.2026)'],
            [$reply->recipient, $reply->locale, $reply->subject],
        );
        self::assertSame(
            "Ihr Feedback zu COIS vom 08.12.2026 um 14:05 Uhr\n"
            ."Kategorie: Fehler\n"
            ."Seite: /statistics/overview\n"
            ."\n"
            ."> Die Grafik ist leer.\n"
            ."> Bitte prüfen.\n"
            ."\n"
            ."COIS\n"
            .'https://cois.example.test',
            $reply->plainText(),
        );
    }

    public function testAnEnglishUserGetsAnEnglishReply(): void
    {
        $feedback = $this->feedback(user: $this->user('ben@example.test', 'en'), message: 'The chart is empty.');

        $reply = $this->composer()->compose($feedback);

        self::assertNotNull($reply);
        self::assertSame(
            ['ben@example.test', 'en', 'Re: Your feedback on COIS (#42, 2026-12-08)'],
            [$reply->recipient, $reply->locale, $reply->subject],
        );
        self::assertSame(
            ['Your feedback on COIS from 2026-12-08 at 14:05', 'Category: Bug', 'Page: /statistics/overview'],
            $reply->header,
        );
    }

    public function testAGuestGetsTheReplyInTheDefaultLocale(): void
    {
        $guest = $this->feedback(guestEmail: 'guest@example.test', message: 'Frage zur Karte');

        $english = $this->composer('en')->compose($guest);
        $german = $this->composer('de')->compose($guest);

        self::assertSame(
            [['guest@example.test', 'en', 'Re: Your feedback on COIS (#42, 2026-12-08)'], ['guest@example.test', 'de', 'Re: Ihr Feedback zu COIS (#42, 08.12.2026)']],
            [[$english?->recipient, $english?->locale, $english?->subject], [$german?->recipient, $german?->locale, $german?->subject]],
        );
        self::assertSame('en', self::getContainer()->getParameter('kernel.default_locale'), 'the application default today');
    }

    public function testAUserWithoutLocaleGetsTheDefaultLocale(): void
    {
        $reply = $this->composer('en')->compose($this->feedback(user: $this->user('carla@example.test', null)));

        self::assertSame('en', $reply?->locale);
    }

    public function testAGuestWithoutAddressHasNoRecipient(): void
    {
        $reply = $this->composer()->compose($this->feedback());

        self::assertNotNull($reply);
        self::assertSame([null, null], [$reply->recipient, $reply->mailtoUrl()]);
    }

    public function testQuarantinedFeedbackGetsNoReply(): void
    {
        $feedback = $this->feedback(guestEmail: 'spam@example.test')
            ->quarantine(['manual'], null, null, new \DateTimeImmutable('2026-12-08 15:00:00'));

        self::assertNull($this->composer()->compose($feedback));
    }

    public function testAMessageOfFourThousandCharactersIsQuotedCompletely(): void
    {
        // 4,000 characters: 160 lines of 24 characters with umlauts, 159 line breaks and a final "!".
        $message = implode("\n", array_fill(0, 160, 'Zeile mit Ümläuten äöüß.')).'!';
        self::assertSame(4000, mb_strlen($message));

        $reply = $this->composer()->compose($this->feedback(user: $this->user('anna@example.test', 'de'), message: $message));

        self::assertNotNull($reply);
        self::assertSame($message, $reply->message);
        self::assertSame(160, substr_count($reply->plainText(), "\n> Zeile mit Ümläuten äöüß."), 'all 160 lines are quoted');
        self::assertStringEndsWith("> Zeile mit Ümläuten äöüß.!\n\nCOIS\nhttps://cois.example.test", $reply->plainText());
        self::assertSame('mailto:anna@example.test?subject=Re%3A%20Ihr%20Feedback%20zu%20COIS%20%28%2342%2C%2008.12.2026%29', $reply->mailtoUrl());
    }

    private function composer(string $defaultLocale = 'en'): FeedbackReplyComposer
    {
        return new FeedbackReplyComposer(
            self::getContainer()->get(TranslatorInterface::class),
            'COIS',
            'https://cois.example.test/',
            $defaultLocale,
        );
    }

    private function user(string $email, ?string $locale): User
    {
        return new User()->setUsername('reply-user')->setEmail($email)->setLocale($locale);
    }

    private function feedback(?User $user = null, ?string $guestEmail = null, string $message = 'Hallo'): Feedback
    {
        // 13:05 UTC is 14:05 in Europe/Berlin, the time zone of the reply.
        self::mockTime(new \DateTimeImmutable('2026-12-08 13:05:00', new \DateTimeZone('UTC')));
        $feedback = new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setPageUrl('https://cois.example.test/statistics/overview?period=2026&hospital=3')
            ->setSubmittedBy($user)
            ->setGuestEmail($guestEmail);
        new \ReflectionProperty(Feedback::class, 'id')->setValue($feedback, 42);

        return $feedback;
    }
}
