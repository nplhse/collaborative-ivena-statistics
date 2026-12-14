<?php

declare(strict_types=1);

namespace App\Tests\Acceptance;

use App\Tests\Support\Browser\CookieConsentTestHelper;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Foundry\Test\Factories;

/**
 * Base of the user-story acceptance tests (#1783): each test class is one story, told in its docblock, and goes
 * through the app as the user would. Details along the way are tested on lower levels (docs/03-development/testing.md).
 */
abstract class AcceptanceTestCase extends WebTestCase
{
    use CookieConsentTestHelper;
    use Factories;
    use HasBrowser;

    protected function setUp(): void
    {
        parent::setUp();
        // Stories sign in and send mail several times; limits of an earlier test must not count.
        self::getContainer()->get('cache.rate_limiter')->clear();
    }

    /**
     * The link to `$path` in the last mail to `$recipient`, as the user would click it.
     */
    protected function linkInMail(string $recipient, string $path): string
    {
        $html = (string) $this->lastMailTo($recipient)->getHtmlBody();
        self::assertSame(1, preg_match('#href="(https?://[^"]*'.preg_quote($path, '#').'[^"]*)"#', $html, $match), sprintf('no link to %s in the mail', $path));

        return html_entity_decode($match[1]);
    }

    /**
     * The last mail to `$recipient` sent during the last request.
     */
    protected function lastMailTo(string $recipient): Email
    {
        $mails = array_values(array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email && \in_array($recipient, array_map(static fn (Address $address): string => $address->getAddress(), $message->getTo()), true),
        ));
        self::assertNotSame([], $mails, sprintf('no mail to %s', $recipient));
        $mail = end($mails);
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
    }
}
