<?php

declare(strict_types=1);

namespace App\Tests\Storage\Integration\Infrastructure\Notification;

use App\Notification\Application\Delivery\NotificationEmailContent;
use App\Storage\Application\Notification\CapacityLevelChange;
use App\Storage\Application\Notification\StorageNotificationParameters;
use App\Storage\Domain\Entity\StorageMeasurement;
use App\Storage\Domain\Enum\CapacityLevel;
use App\Storage\Domain\Enum\CapacitySource;
use App\Storage\Domain\Enum\MeasurementMode;
use App\Storage\Infrastructure\Notification\StorageCapacityAlertNotification;
use App\Storage\Infrastructure\Notification\StorageDailyReportNotification;
use App\Storage\Infrastructure\Notification\StorageEmailCustomizer;
use App\Tests\Support\Storage\StorageMeasurementBuilder;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The storage texts and email rows with the real translations: every variant renders in both languages, and the
 * emails show the right rows. Which emails the customizer takes is a unit test.
 *
 * The translator is taken from the container once per class; it holds no state between translations.
 */
final class StorageEmailCustomizerTest extends KernelTestCase
{
    private const array KNOWN_LEVELS = [CapacityLevel::Normal, CapacityLevel::Notice, CapacityLevel::Warning, CapacityLevel::Critical, CapacityLevel::Exceeded];

    private static TranslatorInterface $translator;

    public static function setUpBeforeClass(): void
    {
        self::bootKernel();
        self::$translator = self::getContainer()->get(TranslatorInterface::class);
        self::ensureKernelShutdown();
    }

    /**
     * Every change between two known levels, for both capacity sources and both languages.
     *
     * @return iterable<string, array{string, CapacityLevel, CapacityLevel, CapacitySource}>
     */
    public static function alertVariants(): iterable
    {
        foreach (['en', 'de'] as $locale) {
            foreach (self::KNOWN_LEVELS as $from) {
                foreach (self::KNOWN_LEVELS as $to) {
                    if ($from === $to) {
                        continue;
                    }
                    foreach ([CapacitySource::Budget, CapacitySource::Filesystem] as $source) {
                        yield sprintf('%s %s to %s, %s', $locale, $from->value, $to->value, $source->value) => [$locale, $from, $to, $source];
                    }
                }
            }
        }
    }

    #[DataProvider('alertVariants')]
    public function testEveryAlertVariantRenders(string $locale, CapacityLevel $from, CapacityLevel $to, CapacitySource $source): void
    {
        $parameters = StorageNotificationParameters::alert($this->measurementFor($to, $source), $this->change($from, $to));

        $texts = $this->texts(StorageCapacityAlertNotification::TYPE, $parameters, $locale);

        $this->assertRendered($texts);
    }

    /**
     * One title per escalated level, one per lower level and one for the way back to normal.
     *
     * @return iterable<string, array{string, CapacityLevel, CapacityLevel, string}>
     */
    public static function alertTitles(): iterable
    {
        yield 'en up to notice' => ['en', CapacityLevel::Normal, CapacityLevel::Notice, 'Storage is filling up'];
        yield 'en up to warning' => ['en', CapacityLevel::Notice, CapacityLevel::Warning, 'Storage is almost full'];
        yield 'en up to critical' => ['en', CapacityLevel::Normal, CapacityLevel::Critical, 'Storage is critically full'];
        yield 'en up to exceeded' => ['en', CapacityLevel::Critical, CapacityLevel::Exceeded, 'Storage capacity exceeded'];
        yield 'en down to critical' => ['en', CapacityLevel::Exceeded, CapacityLevel::Critical, 'Storage usage has dropped to critical'];
        yield 'en down to warning' => ['en', CapacityLevel::Critical, CapacityLevel::Warning, 'Storage usage has dropped to warning'];
        yield 'en down to notice' => ['en', CapacityLevel::Exceeded, CapacityLevel::Notice, 'Storage usage has dropped to notice'];
        yield 'en back to normal' => ['en', CapacityLevel::Warning, CapacityLevel::Normal, 'Storage usage is back to normal'];
        yield 'de up to notice' => ['de', CapacityLevel::Normal, CapacityLevel::Notice, 'Der Speicher füllt sich'];
        yield 'de up to warning' => ['de', CapacityLevel::Notice, CapacityLevel::Warning, 'Der Speicher ist fast voll'];
        yield 'de up to critical' => ['de', CapacityLevel::Normal, CapacityLevel::Critical, 'Der Speicher ist kritisch voll'];
        yield 'de up to exceeded' => ['de', CapacityLevel::Critical, CapacityLevel::Exceeded, 'Speicherkapazität überschritten'];
        yield 'de down to critical' => ['de', CapacityLevel::Exceeded, CapacityLevel::Critical, 'Speichernutzung auf kritisch gesunken'];
        yield 'de down to warning' => ['de', CapacityLevel::Critical, CapacityLevel::Warning, 'Speichernutzung auf Warnung gesunken'];
        yield 'de down to notice' => ['de', CapacityLevel::Exceeded, CapacityLevel::Notice, 'Speichernutzung auf Hinweis gesunken'];
        yield 'de back to normal' => ['de', CapacityLevel::Warning, CapacityLevel::Normal, 'Speichernutzung wieder normal'];
    }

    #[DataProvider('alertTitles')]
    public function testEachChangeHasItsOwnTitle(string $locale, CapacityLevel $from, CapacityLevel $to, string $expected): void
    {
        $parameters = StorageNotificationParameters::alert($this->measurementFor($to, CapacitySource::Budget), $this->change($from, $to));

        $title = self::$translator->trans('storage.capacity_alert.title', StorageCapacityAlertNotification::displayParameters($parameters, $locale), 'notification', $locale);

        self::assertSame($expected, $title);
    }

    /**
     * @return iterable<string, array{StorageMeasurement}>
     */
    private static function reportMeasurements(): iterable
    {
        yield 'budget' => [StorageMeasurementBuilder::create()];
        yield 'filesystem' => [StorageMeasurementBuilder::create(source: CapacitySource::Filesystem, capacityBytes: 5000, filesystemTotalBytes: 5000, filesystemFreeBytes: 1000)];
        yield 'not measured' => [StorageMeasurementBuilder::create(usedBytes: null, level: CapacityLevel::Unknown, databaseBytes: null)];
        yield 'deployer without reference' => [StorageMeasurementBuilder::create(level: CapacityLevel::Unknown, source: CapacitySource::None, capacityBytes: null, mode: MeasurementMode::Deployer)];
    }

    /**
     * @return iterable<string, array{?StorageMeasurement}>
     */
    private static function previousMeasurements(): iterable
    {
        yield 'first report' => [null];
        yield 'up since the day before' => [StorageMeasurementBuilder::create(day: '2026-10-24', usedBytes: 800)];
        yield 'down since five days' => [StorageMeasurementBuilder::create(day: '2026-10-20', usedBytes: 900)];
        yield 'down since the day before' => [StorageMeasurementBuilder::create(day: '2026-10-24', usedBytes: 850)];
    }

    /**
     * Every kind of measurement compared with every kind of previous one, in both languages.
     *
     * @return iterable<string, array{string, StorageMeasurement, ?StorageMeasurement}>
     */
    public static function reportVariants(): iterable
    {
        foreach (['en', 'de'] as $locale) {
            foreach (self::reportMeasurements() as $measurementName => [$measurement]) {
                foreach (self::previousMeasurements() as $previousName => [$previous]) {
                    yield sprintf('%s %s, %s', $locale, $measurementName, $previousName) => [$locale, $measurement, $previous];
                }
            }
        }
    }

    #[DataProvider('reportVariants')]
    public function testEveryReportVariantRenders(string $locale, StorageMeasurement $measurement, ?StorageMeasurement $previous): void
    {
        $parameters = StorageNotificationParameters::report($measurement, $previous);

        $texts = $this->texts(StorageDailyReportNotification::TYPE, $parameters, $locale);

        $this->assertRendered($texts);
    }

    #[DataProvider('reportVariants')]
    public function testEveryReportVariantFillsItsEmailRows(string $locale, StorageMeasurement $measurement, ?StorageMeasurement $previous): void
    {
        $parameters = StorageNotificationParameters::report($measurement, $previous);

        $rows = $this->emailRows(StorageDailyReportNotification::TYPE, $parameters, $locale);

        self::assertStringNotContainsString('{', implode(' | ', [...array_column($rows, 'label'), ...array_column($rows, 'value')]));
    }

    public function testTheGermanReportShowsSizesWithADecimalComma(): void
    {
        $parameters = StorageNotificationParameters::report(
            StorageMeasurementBuilder::create(usedBytes: 256 * 1024 * 1024, capacityBytes: 1024 * 1024 * 1024),
            null,
        );

        [, $title, $message] = $this->texts(StorageDailyReportNotification::TYPE, $parameters, 'de');
        $rows = $this->emailRows(StorageDailyReportNotification::TYPE, $parameters, 'de');

        self::assertSame('Täglicher Speicherbericht: 256,0 MB belegt', $title);
        self::assertStringStartsWith("Die Anwendung belegt 256,0 MB. Vom konfigurierten Budget von 1,00 GB verbleiben 768,0 MB (75\u{00A0}%).", $message);
        self::assertContains(['label' => 'Von der Anwendung belegt', 'value' => '256,0 MB'], $rows);
    }

    public function testAlertEmailRows(): void
    {
        $parameters = StorageNotificationParameters::alert(
            StorageMeasurementBuilder::create(level: CapacityLevel::Warning, source: CapacitySource::Filesystem, capacityBytes: 5000, filesystemTotalBytes: 5000, filesystemFreeBytes: 400),
            $this->change(CapacityLevel::Notice, CapacityLevel::Warning),
        );

        $rows = $this->emailRows(StorageCapacityAlertNotification::TYPE, $parameters, 'en');

        self::assertSame([
            ['label' => 'Level', 'value' => 'notice → warning'],
            ['label' => 'Filesystem', 'value' => '4.9 KB'],
            ['label' => 'In use', 'value' => '4.5 KB (92%)'],
            ['label' => 'Remaining', 'value' => '400 B (8%)'],
        ], $rows);
    }

    public function testReportEmailRowsWithoutReferenceOrMeasurement(): void
    {
        $parameters = StorageNotificationParameters::report(
            StorageMeasurementBuilder::create(usedBytes: null, level: CapacityLevel::Unknown, source: CapacitySource::None, capacityBytes: null, databaseBytes: null),
            null,
        );

        $rows = $this->emailRows(StorageDailyReportNotification::TYPE, $parameters, 'de');

        self::assertSame([
            ['label' => 'Stufe', 'value' => 'unbekannt'],
            ['label' => 'Von der Anwendung belegt', 'value' => 'nicht gemessen'],
            ['label' => 'Datenbank', 'value' => 'nicht gemessen'],
            ['label' => 'Kapazitätsreferenz', 'value' => 'nicht konfiguriert'],
            ['label' => 'Verbleibend', 'value' => 'nicht konfiguriert'],
            ['label' => 'Änderung', 'value' => '–'],
            ['label' => 'Größte Kategorien', 'value' => 'Datenbank: 0 B · Importe: 0 B · Medien: 0 B'],
        ], $rows);
    }

    private function change(CapacityLevel $from, CapacityLevel $to): CapacityLevelChange
    {
        return CapacityLevelChange::between($from, $to) ?? self::fail(sprintf('%s to %s is no change.', $from->value, $to->value));
    }

    private function measurementFor(CapacityLevel $level, CapacitySource $source): StorageMeasurement
    {
        $used = ['normal' => 500, 'notice' => 850, 'warning' => 950, 'critical' => 995, 'exceeded' => 1200][$level->value] ?? null;

        return CapacitySource::Filesystem === $source
            ? StorageMeasurementBuilder::create(usedBytes: 100, level: $level, source: $source, capacityBytes: 1000, filesystemTotalBytes: 1000, filesystemFreeBytes: max(0, 1000 - (int) $used))
            : StorageMeasurementBuilder::create(usedBytes: $used, level: $level);
    }

    /**
     * Title and message of a notification type, with the parameters it shows in that locale.
     *
     * @param array<string, scalar|null> $parameters
     *
     * @return array{string, string, string}
     */
    private function texts(string $prefix, array $parameters, string $locale): array
    {
        $parameters = $this->displayParameters($prefix, $parameters, $locale);

        return [
            $prefix,
            self::$translator->trans($prefix.'.title', $parameters, 'notification', $locale),
            self::$translator->trans($prefix.'.message', $parameters, 'notification', $locale),
        ];
    }

    /**
     * A rendered text is translated, has no placeholder left and no doubled or surrounding spaces.
     *
     * @param array{string, string, string} $texts
     */
    private function assertRendered(array $texts): void
    {
        [$prefix, $title, $message] = $texts;
        foreach ([$prefix.'.title' => $title, $prefix.'.message' => $message] as $key => $text) {
            self::assertNotSame($key, $text);
            self::assertStringNotContainsString('{', $text, $text);
            self::assertStringNotContainsString('  ', $text, $text);
            self::assertSame(trim($text), $text);
        }
    }

    /**
     * @param array<string, scalar|null> $parameters
     *
     * @return list<array{label: string, value: string}>
     */
    private function emailRows(string $type, array $parameters, string $locale): array
    {
        $content = new NotificationEmailContent(
            type: $type,
            locale: $locale,
            parameters: $this->displayParameters($type, $parameters, $locale),
            subject: 'Title',
            htmlTemplate: 'generic',
            context: [],
        );
        new StorageEmailCustomizer(self::$translator)->customize($content, new User());

        /* @var list<array{label: string, value: string}> */
        return $content->context['rows'];
    }

    /**
     * What the email factory hands to the texts and the customizer.
     *
     * @param array<string, scalar|null> $parameters
     *
     * @return array<string, scalar|null>
     */
    private function displayParameters(string $type, array $parameters, string $locale): array
    {
        return StorageDailyReportNotification::TYPE === $type
            ? StorageDailyReportNotification::displayParameters($parameters, $locale)
            : StorageCapacityAlertNotification::displayParameters($parameters, $locale);
    }
}
