<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Unit\Application;

use App\Allocation\Domain\Entity\Hospital;
use App\Engagement\Application\MonthlyReminderEligibility;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthlyReminderEligibilityTest extends TestCase
{
    #[DataProvider('provideHospitals')]
    public function testNamesTheFirstReasonWhyAHospitalCannotGetTheReminder(bool $participating, ?User $owner, ?string $expected): void
    {
        $hospital = new Hospital()->setIsParticipating($participating)->setOwner($owner);

        $error = MonthlyReminderEligibility::errorFor($hospital);

        self::assertSame($expected, $error);
    }

    /**
     * @return iterable<string, array{bool, ?User, ?string}>
     */
    public static function provideHospitals(): iterable
    {
        yield 'eligible' => [true, self::owner('owner@example.test', verified: true), null];
        yield 'not participating, checked first' => [false, null, 'monthly_reminder.error.not_participating'];
        yield 'no owner' => [true, null, 'monthly_reminder.error.no_owner'];
        yield 'blank email' => [true, self::owner('   ', verified: true), 'monthly_reminder.error.no_email'];
        yield 'blank email, checked before verification' => [true, self::owner('', verified: false), 'monthly_reminder.error.no_email'];
        yield 'not verified' => [true, self::owner('owner@example.test', verified: false), 'monthly_reminder.error.email_not_verified'];
    }

    private static function owner(string $email, bool $verified): User
    {
        return new User()->setEmail($email)->setIsVerified($verified);
    }
}
