<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Unit\Application\Overview;

use App\Onboarding\Application\Overview\OnboardingProgressStatus;
use App\Onboarding\Application\Overview\ParticipantOnboardingOverview;
use App\Onboarding\Application\Overview\ParticipantOnboardingRow;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use PHPUnit\Framework\TestCase;

/**
 * Status, name and sorting of the participant table of the admin onboarding overview (#2476).
 */
final class ParticipantOnboardingOverviewTest extends TestCase
{
    public function testStatusFollowsTheStepsDone(): void
    {
        self::assertSame(OnboardingProgressStatus::NotStarted, $this->row(1, 'a', null, 0, null)->status());
        self::assertSame(OnboardingProgressStatus::InProgress, $this->row(2, 'b', null, 3, null)->status());
        self::assertSame(OnboardingProgressStatus::Completed, $this->row(3, 'c', null, 5, null)->status());
    }

    public function testTheDisplayNameIsShownWhenSet(): void
    {
        self::assertSame('Dr. Anna', $this->row(1, 'anna', 'Dr. Anna', 0, null)->name());
        self::assertSame('bernd', $this->row(2, 'bernd', null, 0, null)->name());
    }

    public function testRowsSortByNameAndLastActivity(): void
    {
        $overview = new ParticipantOnboardingOverview(OnboardingStepKey::orderedCases(), [
            $this->row(1, 'zora', null, 2, '2026-11-03 09:00'),
            $this->row(2, 'anna', 'Berta', 1, null),
            $this->row(3, 'carl', null, 4, '2026-11-01 09:00'),
        ], []);

        $names = static fn (array $rows): array => array_map(static fn (ParticipantOnboardingRow $row): string => $row->name(), $rows);

        self::assertSame(['Berta', 'carl', 'zora'], $names($overview->rows(null, null, '', 'name', false)));
        // No activity sorts first ascending; descending puts the latest first.
        self::assertSame(['zora', 'carl', 'Berta'], $names($overview->rows(null, null, '', 'last_activity', true)));
        self::assertSame(['Berta', 'carl', 'zora'], $names($overview->rows(OnboardingProgressStatus::InProgress, null, '', 'last_activity', false)));
        self::assertSame([], $overview->rows(OnboardingProgressStatus::Completed, null, '', 'name', false));
        self::assertSame(0, $overview->completedForStep(OnboardingStepKey::VerifyOwnClinic));
    }

    public function testRowsAreSearchedByNameUsernameAndEmailAndFilteredByCurrentStep(): void
    {
        $overview = new ParticipantOnboardingOverview(OnboardingStepKey::orderedCases(), [
            $this->row(1, 'zora', null, 2, null, OnboardingStepKey::StartFirstImport, 'zora@klinik-nord.test'),
            $this->row(2, 'anna', 'Berta Beispiel', 1, null, OnboardingStepKey::VerifyOwnClinic, 'a@sued.test'),
            $this->row(3, 'carl', null, 1, null, OnboardingStepKey::VerifyOwnClinic, 'carl@nord.test'),
        ], []);

        $ids = static fn (array $rows): array => array_map(static fn (ParticipantOnboardingRow $row): int => $row->userId, $rows);

        self::assertSame([2], $ids($overview->rows(null, null, 'beispiel', 'name', false)), 'display name, any case');
        self::assertSame([2], $ids($overview->rows(null, null, 'ANNA', 'name', false)), 'username');
        self::assertSame([3, 1], $ids($overview->rows(null, null, ' nord ', 'name', false)), 'e-mail, trimmed');
        self::assertSame([2, 3], $ids($overview->rows(null, OnboardingStepKey::VerifyOwnClinic, '', 'name', false)), 'current step');
        self::assertSame([3], $ids($overview->rows(null, OnboardingStepKey::VerifyOwnClinic, 'carl', 'name', false)), 'both');
    }

    private function row(int $id, string $username, ?string $displayName, int $done, ?string $lastActivity, ?OnboardingStepKey $currentStep = null, string $email = ''): ParticipantOnboardingRow
    {
        return new ParticipantOnboardingRow(
            userId: $id,
            username: $username,
            displayName: $displayName,
            registeredAt: new \DateTimeImmutable('2026-10-01 08:00'),
            completedSteps: $done,
            totalSteps: 5,
            currentStep: $currentStep,
            lastActivityAt: null === $lastActivity ? null : new \DateTimeImmutable($lastActivity),
            email: $email,
        );
    }
}
