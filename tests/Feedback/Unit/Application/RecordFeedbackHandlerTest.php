<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Application;

use App\Feedback\Application\FeedbackSpamCheckResult;
use App\Feedback\Application\FeedbackSpamVerdict;
use App\Feedback\Application\RecordFeedbackHandler;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class RecordFeedbackHandlerTest extends TestCase
{
    public function testLongFieldsAreCutByCharactersNotInsideAMultibyteCharacter(): void
    {
        // 63 × "ä" (2 bytes each) + "ü": 64 characters, 128 bytes. Fits the 64-character limit.
        $appVersionAtLimit = str_repeat('ä', 63).'ü';
        // 2069 characters, over the 2048-character limit; a cut after 2047 bytes would split an "ö".
        $pageUrlOverLimit = 'https://example.test/'.str_repeat('ö', 2048);

        $feedback = $this->record(pageUrl: $pageUrlOverLimit, userAgent: str_repeat('é', 10), appVersion: $appVersionAtLimit);

        $pageUrl = (string) $feedback->getPageUrl();
        self::assertSame(2048, mb_strlen($pageUrl));
        self::assertSame('https://example.test/'.str_repeat('ö', 2026).'…', $pageUrl);
        self::assertTrue(mb_check_encoding($pageUrl, 'UTF-8'));
        self::assertSame(str_repeat('é', 10), $feedback->getUserAgent(), 'Short values stay unchanged.');
        self::assertSame($appVersionAtLimit, $feedback->getAppVersion(), 'A value of exactly the limit is not cut.');
    }

    public function testAppVersionOverTheLimitEndsWithAnEllipsis(): void
    {
        $feedback = $this->record(pageUrl: '/', userAgent: null, appVersion: str_repeat('ü', 65));

        self::assertSame(str_repeat('ü', 63).'…', $feedback->getAppVersion());
    }

    private function record(string $pageUrl, ?string $userAgent, ?string $appVersion): Feedback
    {
        $persisted = null;
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('persist')->willReturnCallback(
            static function (object $entity) use (&$persisted): void {
                $persisted = $entity;
            },
        );

        $handler = new RecordFeedbackHandler($entityManager, $this->createStub(EventDispatcherInterface::class), new MockClock());
        $handler->execute(
            FeedbackCategory::BUG,
            'Message',
            null,
            null,
            $pageUrl,
            null,
            null,
            $userAgent,
            $appVersion,
            new FeedbackSpamCheckResult(FeedbackSpamVerdict::ACCEPT, 0),
        );

        self::assertInstanceOf(Feedback::class, $persisted);

        return $persisted;
    }
}
