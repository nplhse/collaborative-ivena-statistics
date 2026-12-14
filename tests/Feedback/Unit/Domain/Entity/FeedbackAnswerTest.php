<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Unit\Domain\Entity;

use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackStatus;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\TestCase;

final class FeedbackAnswerTest extends TestCase
{
    public function testNewFeedbackIsNotAnswered(): void
    {
        $feedback = new Feedback();

        self::assertSame([false, null, null], [$feedback->isAnswered(), $feedback->getAnsweredAt(), $feedback->getAnsweredBy()]);
    }

    public function testMarkingAsAnsweredSetsTheStatusAndRecordsWhoAndWhen(): void
    {
        $administrator = new User();
        $at = new \DateTimeImmutable('2026-12-09 10:15:00');

        $feedback = new Feedback()->markAnswered($administrator, $at);

        self::assertSame(
            [FeedbackStatus::DONE, true, $at, $administrator],
            [$feedback->getStatus(), $feedback->isAnswered(), $feedback->getAnsweredAt(), $feedback->getAnsweredBy()],
        );
    }

    public function testReopeningClearsTheAnswer(): void
    {
        $feedback = new Feedback()->markAnswered(new User(), new \DateTimeImmutable('2026-12-09 10:15:00'));

        $feedback->setStatus(FeedbackStatus::NEW);

        self::assertSame(
            [FeedbackStatus::NEW, false, null, null],
            [$feedback->getStatus(), $feedback->isAnswered(), $feedback->getAnsweredAt(), $feedback->getAnsweredBy()],
        );
    }

    public function testSettingDoneByHandKeepsTheAnswerAndRecordsNone(): void
    {
        $administrator = new User();
        $at = new \DateTimeImmutable('2026-12-09 10:15:00');
        $answered = new Feedback()->markAnswered($administrator, $at)->setStatus(FeedbackStatus::DONE);
        $doneByHand = new Feedback()->setStatus(FeedbackStatus::DONE);

        self::assertSame([$at, $administrator], [$answered->getAnsweredAt(), $answered->getAnsweredBy()], 'saving the edit form again keeps the answer');
        self::assertSame([FeedbackStatus::DONE, false], [$doneByHand->getStatus(), $doneByHand->isAnswered()], 'done without the action is not answered');
    }
}
