<?php

declare(strict_types=1);

namespace App\Tests\Feedback\Integration\Application;

use App\Feedback\Application\FeedbackQuarantineReview;
use App\Feedback\Domain\Entity\Feedback;
use App\Feedback\Domain\Enum\FeedbackCategory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Now is 2026-11-13 10:00:00; the quarantined entries were classified on 2026-11-10 08:00:00.
 */
final class FeedbackQuarantineReviewTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::mockTime('2026-11-13 10:00:00');
    }

    public function testReleaseStoresTheReleaseOfQuarantinedEntriesAndSkipsNormalOnes(): void
    {
        $quarantined = $this->store($this->quarantined('Token spam'));
        $normal = $this->store($this->normal('A real bug'));

        $released = $this->review()->release([$quarantined, $normal], $this->reviewer());

        self::assertSame(1, $released);
        self::assertSame(
            [
                ['message' => 'Token spam', 'classification' => 'normal', 'classified_at' => '2026-11-13 10:00:00'],
                ['message' => 'A real bug', 'classification' => 'normal', 'classified_at' => null],
            ],
            $this->connection()->fetchAllAssociative('SELECT message, classification, classified_at FROM feedback ORDER BY id'),
        );
    }

    public function testDeleteRemovesQuarantinedEntriesOnly(): void
    {
        $normal = $this->store($this->normal('A real bug'));
        $quarantined = $this->store($this->quarantined('Token spam'));

        $deleted = $this->review()->delete([$normal, $quarantined]);

        self::assertSame(1, $deleted);
        self::assertSame(['A real bug'], $this->connection()->fetchFirstColumn('SELECT message FROM feedback'));
    }

    public function testQuarantiningAQuarantinedEntryKeepsItsClassification(): void
    {
        $feedback = $this->store($this->quarantined('Token spam'));

        $this->review()->quarantine($feedback, $this->reviewer());

        self::assertSame(
            ['classification_reasons' => '["token_only_message"]', 'spam_score' => 7, 'classified_at' => '2026-11-10 08:00:00', 'classified_by_id' => null],
            $this->connection()->fetchAssociative('SELECT classification_reasons, spam_score, classified_at, classified_by_id FROM feedback'),
        );
    }

    public function testQuarantiningANormalEntryStoresTheReviewer(): void
    {
        $feedback = $this->store($this->normal('Missed spam'));
        $reviewer = $this->reviewer();

        $this->review()->quarantine($feedback, $reviewer);

        self::assertSame(
            ['classification' => 'quarantined', 'classification_reasons' => '["manual"]', 'classified_at' => '2026-11-13 10:00:00', 'classified_by_id' => $reviewer->getId()],
            $this->connection()->fetchAssociative('SELECT classification, classification_reasons, classified_at, classified_by_id FROM feedback'),
        );
    }

    private function review(): FeedbackQuarantineReview
    {
        return self::getContainer()->get(FeedbackQuarantineReview::class);
    }

    private function reviewer(): User
    {
        return UserFactory::new()->asAdmin()->create();
    }

    private function normal(string $message): Feedback
    {
        return new Feedback()
            ->setCategory(FeedbackCategory::BUG)
            ->setMessage($message)
            ->setPageUrl('https://example.test/');
    }

    private function quarantined(string $message): Feedback
    {
        return $this->normal($message)->quarantine(['token_only_message'], 7, null, new \DateTimeImmutable('2026-11-10 08:00:00'));
    }

    private function store(Feedback $feedback): Feedback
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($feedback);
        $entityManager->flush();

        return $feedback;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
