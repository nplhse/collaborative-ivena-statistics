<?php

declare(strict_types=1);

namespace App\Feedback\Application\Reply;

/**
 * A prepared reply to a feedback entry (#2395): everything around the answer, which the administrator writes in
 * the mail program. The original message is always complete, never shortened.
 */
final readonly class FeedbackReply
{
    /**
     * Longest `mailto:` link the mail button carries with the text as body. Some mail programs cut or refuse
     * longer links (Outlook on Windows at about 2,000 characters); above it the link has recipient and subject
     * only and the page copies the text to the clipboard instead.
     */
    public const int MAILTO_SAFE_LENGTH = 2000;

    /** Empty lines above the text in the mail body, for the answer. */
    public const int ANSWER_LINES = 3;

    /**
     * @param string       $locale  language of subject and text: the user's locale, or the default locale for guests
     * @param list<string> $header  what the feedback was about: date, category, page path
     * @param string       $message the complete original message, line breaks normalised to "\n"
     * @param list<string> $closing platform name and URL
     */
    public function __construct(
        public ?string $recipient,
        public string $locale,
        public string $subject,
        public array $header,
        public string $message,
        public array $closing,
    ) {
    }

    /** Header, the message quoted line by line with "> ", and closing, separated by empty lines. */
    public function plainText(): string
    {
        $quoted = implode("\n", array_map(
            static fn (string $line): string => '' === $line ? '>' : '> '.$line,
            explode("\n", $this->message),
        ));

        return implode("\n\n", array_filter([
            implode("\n", $this->header),
            $quoted,
            implode("\n", $this->closing),
        ], static fn (string $part): bool => '' !== $part));
    }

    /** The link with recipient, subject and the text as body, or null without a recipient. */
    public function fullMailtoUrl(): ?string
    {
        if (null === $this->recipient) {
            return null;
        }

        $body = str_repeat("\r\n", self::ANSWER_LINES).str_replace("\n", "\r\n", $this->plainText());

        return $this->mailtoBase().'&body='.rawurlencode($body);
    }

    /** Whether the link with the text stays within {@see self::MAILTO_SAFE_LENGTH}. */
    public function mailtoCarriesText(): bool
    {
        $url = $this->fullMailtoUrl();

        return null !== $url && \strlen($url) <= self::MAILTO_SAFE_LENGTH;
    }

    /**
     * The link of the mail button: with the text as body while it is short enough, otherwise recipient and subject
     * only (the page then copies the text). Null without a recipient.
     */
    public function mailtoUrl(): ?string
    {
        if (null === $this->recipient) {
            return null;
        }

        return $this->mailtoCarriesText() ? $this->fullMailtoUrl() : $this->mailtoBase();
    }

    private function mailtoBase(): string
    {
        // RFC 6068: the address keeps its "@"; everything else is percent-encoded as UTF-8, spaces as %20.
        return 'mailto:'.str_replace('%40', '@', rawurlencode((string) $this->recipient)).'?subject='.rawurlencode($this->subject);
    }
}
