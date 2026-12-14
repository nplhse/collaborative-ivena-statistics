<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Domain\Entity;

use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestComment;
use App\Research\Domain\Enum\Visibility;
use App\Research\Domain\Exception\DataRequestException;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Redaction of a comment's body (ADR 052, section 6): the same length rule as a new comment, and the time is kept.
 */
final class DataRequestCommentTest extends TestCase
{
    public function testARedactionReplacesTheTrimmedBodyAndKeepsTheTime(): void
    {
        $comment = $this->comment('Call me at 0171 5550123.');

        $comment->redact('  Please use the forum.  ', new \DateTimeImmutable('2026-12-10 10:00'));

        self::assertSame('Please use the forum.', $comment->getBody());
        self::assertEquals(new \DateTimeImmutable('2026-12-10 10:00'), $comment->getRedactedAt());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'only spaces' => ['   '];
        yield 'too long' => [str_repeat('x', DataRequestComment::MAX_LENGTH + 1)];
    }

    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefusedAndNothingChanges(string $body): void
    {
        $comment = $this->comment('Call me at 0171 5550123.');

        try {
            $comment->redact($body, new \DateTimeImmutable('2026-12-10 10:00'));
            self::fail('The body must be refused.');
        } catch (DataRequestException) {
        }

        self::assertSame('Call me at 0171 5550123.', $comment->getBody());
        self::assertNull($comment->getRedactedAt());
    }

    private function comment(string $body): DataRequestComment
    {
        $request = new DataRequest(new User(), $this->content(), new \DateTimeImmutable('2026-11-25 10:00'));
        $request->addComment(new User(), $body, Visibility::Public, null, new \DateTimeImmutable('2026-11-26 10:00'));

        return $request->getTopLevelComments()[0];
    }

    private function content(): DataRequestContent
    {
        return new DataRequestContent(
            title: 'Stroke pathways',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable('2024-12-31'),
            population: 'All allocations',
            variables: 'Age, PZC',
            granularity: 'Month and hospital group',
            recipients: 'Research team',
            enrichmentDetails: null,
            singleCases: false,
            description: 'Description',
            dataNeeds: 'Data needs',
            responsiblePersons: 'Dr. A',
            conflictsOfInterest: 'none',
            ethics: 'Not needed',
        );
    }
}
