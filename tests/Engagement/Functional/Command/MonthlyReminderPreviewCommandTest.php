<?php

declare(strict_types=1);

namespace App\Tests\Engagement\Functional\Command;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Repository\HospitalRepository;
use App\Engagement\Application\MonthlyReminderContentBuilder;
use App\Engagement\Application\MonthlyReminderEmailFooter;
use App\Engagement\Application\MonthlyReminderNotificationType;
use App\Engagement\Application\MonthlyReminderSender;
use App\Engagement\UI\Console\Command\MonthlyReminderPreviewCommand;
use App\Import\Domain\Enum\ImportStatus;
use App\Import\Infrastructure\Factory\ImportFactory;
use App\Shared\Application\Locale\LocaleResolver;
use App\Shared\Infrastructure\Mail\LocalMailCatcher;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\Tests\Support\Notification\NotificationPreferenceTestState;
use App\User\Domain\Entity\User;
use App\User\Domain\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Options, output and sending of the preview command. The numbers in the reminder are tested in
 * MonthlyReminderContentBuilderTest and the Twig tests. Now is 01.07.2026 08:00 (Berlin).
 */
final class MonthlyReminderPreviewCommandTest extends DatabaseKernelTestCase
{
    use ClockSensitiveTrait;
    use MailerAssertionsTrait;

    #[\Override]
    protected function setUp(): void
    {
        self::bootKernel();
        self::mockTime('2026-07-01 08:00:00');
    }

    public function testRequiresHospitalOption(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute([]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Option --hospital-id is required', $tester->getDisplay());
    }

    public function testFailsWhenHospitalIsNotFound(): void
    {
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital-id' => '999999']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('not found', $tester->getDisplay());
    }

    public function testWritesHtmlPreviewToStdout(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => '2026-06-17']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('<!DOCTYPE html>', $tester->getDisplay());
    }

    /**
     * #2277: the preview has the footer of the delivered email, with the label of the reminder and the link to its
     * notification setting.
     */
    public function testThePreviewHasTheFooterOfTheDeliveredEmail(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $tester = $this->tester();

        $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => '2026-06-17']);

        $html = $tester->getDisplay();
        self::assertStringContainsString('data-testid="email-footer"', $html);
        self::assertStringContainsString('because &quot;Data import reminder&quot; is switched on in your settings', $html);
        self::assertStringContainsString('/settings/notifications?type=engagement.monthly_reminder#notification-type-engagement.monthly_reminder', $html);
    }

    /**
     * "-1 month" counts from the mocked 01.07.2026, not from the wall clock: reference date 01.06.2026, so the
     * preview reports April 2026 and asks for the May upload (#2181).
     */
    public function testARelativeDateCountsFromTheAppClock(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => '-1 month']);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('April 2026', $tester->getDisplay());
        self::assertStringContainsString('May 2026', $tester->getDisplay());
    }

    public function testAnUnreadableDateIsRejected(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => 'not a date']);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Could not read --date', $tester->getDisplay());
    }

    public function testPreviewRendersGermanTemplateForGermanOwner(): void
    {
        $hospital = $this->createHospital($this->createOwner('de'), 'Deutsches Testkrankenhaus');
        $tester = $this->tester();

        $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => '2026-06-17']);

        $output = $tester->getDisplay();
        self::assertStringContainsString('Monatsübersicht: Deutsches Testkrankenhaus', $output);
        self::assertStringContainsString('Mai 2026', $output);
        self::assertStringContainsString('/statistics/reports/monthly', $output);
        self::assertStringNotContainsString('data-testid="monthly-reminder-closed-department"', $output);
        self::assertStringContainsString('Plattform-Trends', $output);
    }

    /**
     * A recent import makes the reminder personalized: the closed-department block sits in the clinical profile,
     * which comes after the allocation trend; the call to action to the monthly report comes first.
     */
    public function testPersonalizedPreviewPlacesClosedDepartmentInClinicalProfile(): void
    {
        $owner = $this->createOwner('de');
        $hospital = $this->createHospital($owner, 'Deutsches Testkrankenhaus');
        ImportFactory::createOne([
            'hospital' => $hospital,
            'createdBy' => $owner,
            'createdAt' => new \DateTimeImmutable('2026-05-10'),
            'status' => ImportStatus::COMPLETED,
        ]);
        $tester = $this->tester();

        $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--date' => '2026-06-17']);

        $output = $tester->getDisplay();
        $ctaPos = strpos($output, 'Monatsbericht ansehen');
        $trendPos = strpos($output, 'Zuweisungstrend');
        $profilePos = strpos($output, 'Klinisches Profil');
        $closedDepartmentPos = strpos($output, 'data-testid="monthly-reminder-closed-department"');
        self::assertNotContains(false, [$ctaPos, $trendPos, $profilePos, $closedDepartmentPos]);
        self::assertLessThan($trendPos, $ctaPos);
        self::assertLessThan($profilePos, $trendPos);
        self::assertLessThan($closedDepartmentPos, $profilePos);
        self::assertStringContainsString('Im Monatsbericht ansehen', $output);
        self::assertStringNotContainsString('trotz Abmeldung', $output);
    }

    public function testSendFailsForOptedOutOwnerAndShowsHint(): void
    {
        $owner = $this->createOwner();
        new NotificationPreferenceTestState(self::getContainer()->get(Connection::class))->switchOff($owner, MonthlyReminderNotificationType::TYPE);
        $hospital = $this->createHospital($owner);
        $tester = $this->tester();

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--send' => true, '--date' => '2026-06-17']);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('switched the monthly reminder off', $tester->getDisplay());
    }

    public function testWritesHtmlPreviewToFile(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $outputPath = (string) tempnam(sys_get_temp_dir(), 'monthly-reminder-preview-');
        $tester = $this->tester();

        $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--output' => $outputPath, '--date' => '2026-06-17']);

        $html = (string) file_get_contents($outputPath);
        unlink($outputPath);
        self::assertStringContainsString('Wrote preview to', $tester->getDisplay());
        self::assertStringContainsString('<!DOCTYPE html>', $html);
    }

    public function testCatcherModeSendsTheReminderAndPrintsTheWebUiUrl(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        // Stands in for Mailpit's SMTP port; the test mailer itself uses the null transport.
        $catcherSmtp = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($catcherSmtp);
        $tester = new CommandTester($this->command('smtp://127.0.0.1:1025', new LocalMailCatcher($this->port($catcherSmtp))));

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--send' => true]);

        fclose($catcherSmtp);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('Sent reminder to preview-owner@example.test', $tester->getDisplay());
        self::assertStringContainsString('Open the mail catcher: http://127.0.0.1:8025', $tester->getDisplay());
        self::assertEmailCount(1);
    }

    public function testCatcherModeFailsWhenTheCatcherIsNotRunning(): void
    {
        $hospital = $this->createHospital($this->createOwner());
        $closed = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($closed);
        $closedPort = $this->port($closed);
        fclose($closed);
        $tester = new CommandTester($this->command('smtp://127.0.0.1:1025', new LocalMailCatcher($closedPort)));

        $exitCode = $tester->execute(['--hospital-id' => (string) $hospital->getId(), '--send' => true]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Mailpit is not reachable', $tester->getDisplay());
        self::assertEmailCount(0);
    }

    private function tester(): CommandTester
    {
        return new CommandTester(self::getContainer()->get(MonthlyReminderPreviewCommand::class));
    }

    private function command(string $mailerDsn, LocalMailCatcher $mailCatcher): MonthlyReminderPreviewCommand
    {
        $container = self::getContainer();

        return new MonthlyReminderPreviewCommand(
            $container->get(HospitalRepository::class),
            $container->get(MonthlyReminderContentBuilder::class),
            $container->get(BodyRendererInterface::class),
            $container->get(LocaleResolver::class),
            $container->get(MonthlyReminderSender::class),
            $container->get(TranslatorInterface::class),
            $mailCatcher,
            $mailerDsn,
            $container->get(ClockInterface::class),
            $container->get(MonthlyReminderEmailFooter::class),
        );
    }

    /**
     * @param resource $server
     */
    private function port($server): int
    {
        $name = (string) stream_socket_get_name($server, false);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function createOwner(string $locale = 'en'): User
    {
        return UserFactory::createOne(['email' => 'preview-owner@example.test', 'isVerified' => true, 'locale' => $locale]);
    }

    private function createHospital(User $owner, string $name = 'Preview Hospital'): Hospital
    {
        return HospitalFactory::createOne(['owner' => $owner, 'name' => $name, 'isParticipating' => true]);
    }
}
