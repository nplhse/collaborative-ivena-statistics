<?php

declare(strict_types=1);

namespace App\Tests\Onboarding\Unit\Application;

use App\Onboarding\Application\OnboardingStepRules;
use App\Onboarding\Domain\Enum\OnboardingStepKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Access as [clinic access, allocation import, statistics]: an owner has all three, a grantee with VIEW only has clinic
 * access alone, a participant without a hospital has none.
 */
#[CoversClass(OnboardingStepRules::class)]
final class OnboardingStepRulesTest extends TestCase
{
    private const array OWNER = [true, true, true];
    private const array VIEW_ONLY = [true, false, false];
    private const array NO_HOSPITAL = [false, false, false];

    private const string VERIFY = 'verify_own_clinic';
    private const string IMPORT = 'start_first_import';
    private const string EXPLORE = 'view_explore_data';

    /** @return iterable<string, array{OnboardingStepKey, array{bool, bool, bool}, array<string, bool>, bool}> */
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
        yield 'view only: verifying is open' => [OnboardingStepKey::VerifyOwnClinic, self::VIEW_ONLY, [], true];
        yield 'view only: the import stays locked' => [OnboardingStepKey::StartFirstImport, self::VIEW_ONLY, [self::VERIFY => true], false];
        yield 'view only: exploring needs no permission' => [OnboardingStepKey::ViewExploreData, self::VIEW_ONLY, [self::VERIFY => true, self::IMPORT => true], true];
        yield 'view only: the statistics stay locked' => [OnboardingStepKey::ViewOverviewStatistics, self::VIEW_ONLY, [self::VERIFY => true, self::IMPORT => true, self::EXPLORE => true], false];
    }

    /**
     * @param array{bool, bool, bool} $access
     * @param array<string, bool>     $persisted
     */
    #[DataProvider('availability')]
    public function testIsAvailable(OnboardingStepKey $step, array $access, array $persisted, bool $expected): void
    {
        $available = OnboardingStepRules::isAvailable($step, $access[0], $access[1], $access[2], $persisted);

        self::assertSame($expected, $available);
    }

    /** @return iterable<string, array{OnboardingStepKey, bool, array<string, bool>, bool}> */
    public static function completion(): iterable
    {
        yield 'the request completes through clinic access' => [OnboardingStepKey::RequestClinicAccess, true, [], true];
        yield 'a stored request without access is ignored' => [OnboardingStepKey::RequestClinicAccess, false, ['request_clinic_access' => true], false];
        yield 'a stored step is completed' => [OnboardingStepKey::VerifyOwnClinic, false, [self::VERIFY => true], true];
        yield 'a step stored as not completed' => [OnboardingStepKey::VerifyOwnClinic, true, [self::VERIFY => false], false];
        yield 'clinic access completes no other step' => [OnboardingStepKey::VerifyOwnClinic, true, [], false];
    }

    /** @param array<string, bool> $persisted */
    #[DataProvider('completion')]
    public function testIsCompleted(OnboardingStepKey $step, bool $hasClinicAccess, array $persisted, bool $expected): void
    {
        $completed = OnboardingStepRules::isCompleted($step, $hasClinicAccess, $persisted);

        self::assertSame($expected, $completed);
    }

    /** @return iterable<string, array{OnboardingStepKey, bool, bool}> */
    public static function autoCompletion(): iterable
    {
        yield 'request with clinic access' => [OnboardingStepKey::RequestClinicAccess, true, true];
        yield 'request without clinic access' => [OnboardingStepKey::RequestClinicAccess, false, false];
        yield 'verification with clinic access' => [OnboardingStepKey::VerifyOwnClinic, true, false];
    }

    #[DataProvider('autoCompletion')]
    public function testOnlyTheRequestIsCompletedAutomatically(OnboardingStepKey $step, bool $hasClinicAccess, bool $expected): void
    {
        $autoCompleted = OnboardingStepRules::isAutoCompleted($step, $hasClinicAccess);

        self::assertSame($expected, $autoCompleted);
    }
}
