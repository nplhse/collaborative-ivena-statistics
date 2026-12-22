<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Unit\Application;

use App\Onboarding\Application\OnboardingStepRules;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use App\Onboarding\Domain\Enum\SubmissionRhythmStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Access as [clinic access, allocation import, statistics, submission rhythm]: an owner has all three permissions, a
 * grantee with VIEW only has clinic access alone, a participant without a hospital has none. Only owners have a
 * submission rhythm to choose (#2204).
 */
#[CoversClass(OnboardingStepRules::class)]
final class OnboardingStepRulesTest extends TestCase
{
    private const array OWNER = [true, true, true, SubmissionRhythmStatus::Chosen];
    private const array OWNER_WITHOUT_RHYTHM = [true, true, true, SubmissionRhythmStatus::Missing];
    private const array VIEW_ONLY = [true, false, false, SubmissionRhythmStatus::NotApplicable];
    private const array NO_HOSPITAL = [false, false, false, SubmissionRhythmStatus::NotApplicable];

    private const string VERIFY = 'verify_own_clinic';
    private const string RHYTHM = 'choose_submission_rhythm';
    private const string IMPORT = 'start_first_import';
    private const string EXPLORE = 'view_explore_data';

    /** @return iterable<string, array{OnboardingStepKey, array{bool, bool, bool, SubmissionRhythmStatus}, array<string, bool>, bool}> */
    public static function availability(): iterable
    {
        yield 'no hospital: the request is open' => [OnboardingStepKey::RequestClinicAccess, self::NO_HOSPITAL, [], true];
        yield 'no hospital: verifying is locked' => [OnboardingStepKey::VerifyOwnClinic, self::NO_HOSPITAL, [], false];
        yield 'no hospital: a stored verification does not open it' => [OnboardingStepKey::VerifyOwnClinic, self::NO_HOSPITAL, [self::VERIFY => true], false];
        yield 'no hospital: a stored request does not open exploring' => [OnboardingStepKey::ViewExploreData, self::NO_HOSPITAL, ['request_clinic_access' => true, self::VERIFY => true, self::IMPORT => true], false];
        yield 'no hospital: exploring is locked' => [OnboardingStepKey::ViewExploreData, self::NO_HOSPITAL, [], false];
        yield 'owner: the request is closed' => [OnboardingStepKey::RequestClinicAccess, self::OWNER, [], false];
        yield 'owner: verifying is open' => [OnboardingStepKey::VerifyOwnClinic, self::OWNER, [], true];
        yield 'owner: the import waits for the verification' => [OnboardingStepKey::StartFirstImport, self::OWNER, [], false];
        yield 'owner: the import opens after the verification' => [OnboardingStepKey::StartFirstImport, self::OWNER, [self::VERIFY => true], true];
        yield 'owner: exploring waits for the import' => [OnboardingStepKey::ViewExploreData, self::OWNER, [self::VERIFY => true], false];
        yield 'owner: exploring opens after the import' => [OnboardingStepKey::ViewExploreData, self::OWNER, [self::VERIFY => true, self::IMPORT => true], true];
        yield 'owner: the statistics wait for exploring' => [OnboardingStepKey::ViewOverviewStatistics, self::OWNER, [self::VERIFY => true, self::IMPORT => true], false];
        yield 'owner: the statistics open after exploring' => [OnboardingStepKey::ViewOverviewStatistics, self::OWNER, [self::VERIFY => true, self::IMPORT => true, self::EXPLORE => true], true];
        yield 'owner without rhythm: choosing waits for the verification' => [OnboardingStepKey::ChooseSubmissionRhythm, self::OWNER_WITHOUT_RHYTHM, [], false];
        yield 'owner without rhythm: choosing opens after the verification' => [OnboardingStepKey::ChooseSubmissionRhythm, self::OWNER_WITHOUT_RHYTHM, [self::VERIFY => true], true];
        yield 'owner without rhythm: the import waits for the rhythm' => [OnboardingStepKey::StartFirstImport, self::OWNER_WITHOUT_RHYTHM, [self::VERIFY => true], false];
        yield 'owner without rhythm: the import opens once the rhythm step is marked done' => [OnboardingStepKey::StartFirstImport, self::OWNER_WITHOUT_RHYTHM, [self::VERIFY => true, self::RHYTHM => true], true];
        yield 'view only: choosing a rhythm does not apply' => [OnboardingStepKey::ChooseSubmissionRhythm, self::VIEW_ONLY, [self::VERIFY => true], false];
        yield 'view only: verifying is open' => [OnboardingStepKey::VerifyOwnClinic, self::VIEW_ONLY, [], true];
        yield 'view only: the import stays locked' => [OnboardingStepKey::StartFirstImport, self::VIEW_ONLY, [self::VERIFY => true], false];
        yield 'view only: exploring needs no permission' => [OnboardingStepKey::ViewExploreData, self::VIEW_ONLY, [self::VERIFY => true, self::IMPORT => true], true];
        yield 'view only: the statistics stay locked' => [OnboardingStepKey::ViewOverviewStatistics, self::VIEW_ONLY, [self::VERIFY => true, self::IMPORT => true, self::EXPLORE => true], false];
    }

    /**
     * @param array{bool, bool, bool, SubmissionRhythmStatus} $access
     * @param array<string, bool>                             $persisted
     */
    #[DataProvider('availability')]
    public function testIsAvailable(OnboardingStepKey $step, array $access, array $persisted, bool $expected): void
    {
        $available = OnboardingStepRules::isAvailable($step, $access[0], $access[1], $access[2], $access[3], $persisted);

        self::assertSame($expected, $available);
    }

    /** @return iterable<string, array{OnboardingStepKey, bool, SubmissionRhythmStatus, array<string, bool>, bool}> */
    public static function completion(): iterable
    {
        $chosen = SubmissionRhythmStatus::Chosen;
        $missing = SubmissionRhythmStatus::Missing;

        yield 'the request completes through clinic access' => [OnboardingStepKey::RequestClinicAccess, true, $chosen, [], true];
        yield 'a stored request without access is ignored' => [OnboardingStepKey::RequestClinicAccess, false, $chosen, ['request_clinic_access' => true], false];
        yield 'a stored step is completed' => [OnboardingStepKey::VerifyOwnClinic, false, $chosen, [self::VERIFY => true], true];
        yield 'a step stored as not completed' => [OnboardingStepKey::VerifyOwnClinic, true, $chosen, [self::VERIFY => false], false];
        yield 'clinic access completes no other step' => [OnboardingStepKey::VerifyOwnClinic, true, $chosen, [], false];
        yield 'the rhythm step completes through a chosen rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, true, $chosen, [self::VERIFY => true], true];
        yield 'the rhythm step stays open without a rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, true, $missing, [self::VERIFY => true], false];
        yield 'the rhythm step can be marked done without a rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, true, $missing, [self::VERIFY => true, self::RHYTHM => true], true];
        yield 'the rhythm step counts as done when a later step is done' => [OnboardingStepKey::ChooseSubmissionRhythm, true, $missing, [self::VERIFY => true, self::EXPLORE => true], true];
        yield 'an earlier step done does not complete the rhythm step' => [OnboardingStepKey::ChooseSubmissionRhythm, true, $missing, [self::VERIFY => true], false];
        yield 'the rhythm step counts as done when it does not apply' => [OnboardingStepKey::ChooseSubmissionRhythm, true, SubmissionRhythmStatus::NotApplicable, [], true];
    }

    /** @param array<string, bool> $persisted */
    #[DataProvider('completion')]
    public function testIsCompleted(OnboardingStepKey $step, bool $hasClinicAccess, SubmissionRhythmStatus $submissionRhythm, array $persisted, bool $expected): void
    {
        $completed = OnboardingStepRules::isCompleted($step, $hasClinicAccess, $submissionRhythm, $persisted);

        self::assertSame($expected, $completed);
    }

    /** @return iterable<string, array{OnboardingStepKey, bool, SubmissionRhythmStatus, bool}> */
    public static function autoCompletion(): iterable
    {
        yield 'request with clinic access' => [OnboardingStepKey::RequestClinicAccess, true, SubmissionRhythmStatus::Missing, true];
        yield 'request without clinic access' => [OnboardingStepKey::RequestClinicAccess, false, SubmissionRhythmStatus::Chosen, false];
        yield 'verification with clinic access' => [OnboardingStepKey::VerifyOwnClinic, true, SubmissionRhythmStatus::Chosen, false];
        yield 'rhythm step with a chosen rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, true, SubmissionRhythmStatus::Chosen, true];
        yield 'rhythm step without a rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, true, SubmissionRhythmStatus::Missing, false];
        yield 'rhythm step that does not apply' => [OnboardingStepKey::ChooseSubmissionRhythm, true, SubmissionRhythmStatus::NotApplicable, false];
    }

    #[DataProvider('autoCompletion')]
    public function testOnlyTheRequestAndTheRhythmAreCompletedAutomatically(OnboardingStepKey $step, bool $hasClinicAccess, SubmissionRhythmStatus $submissionRhythm, bool $expected): void
    {
        $autoCompleted = OnboardingStepRules::isAutoCompleted($step, $hasClinicAccess, $submissionRhythm);

        self::assertSame($expected, $autoCompleted);
    }

    /** @return iterable<string, array{OnboardingStepKey, SubmissionRhythmStatus, bool}> */
    public static function applicability(): iterable
    {
        yield 'rhythm step for an owner without rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, SubmissionRhythmStatus::Missing, true];
        yield 'rhythm step for an owner with rhythm' => [OnboardingStepKey::ChooseSubmissionRhythm, SubmissionRhythmStatus::Chosen, true];
        yield 'rhythm step without an owned hospital' => [OnboardingStepKey::ChooseSubmissionRhythm, SubmissionRhythmStatus::NotApplicable, false];
        yield 'other steps without an owned hospital' => [OnboardingStepKey::StartFirstImport, SubmissionRhythmStatus::NotApplicable, true];
    }

    #[DataProvider('applicability')]
    public function testOnlyTheRhythmStepCanBeLeftOut(OnboardingStepKey $step, SubmissionRhythmStatus $submissionRhythm, bool $expected): void
    {
        self::assertSame($expected, OnboardingStepRules::isApplicable($step, $submissionRhythm));
    }
}
