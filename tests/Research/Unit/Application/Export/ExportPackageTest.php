<?php

declare(strict_types=1);

namespace App\Tests\Research\Unit\Application\Export;

use App\Research\Application\Export\ExportFile;
use App\Research\Application\Export\ExportPackage;
use App\Research\Domain\Entity\DataRequest;
use App\Research\Domain\Entity\DataRequestExportRun;
use App\Research\Domain\Enum\QueryKind;
use App\Research\Domain\ValueObject\DataRequestContent;
use App\User\Domain\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * The source an export archive names (#1807): the title and home page of the installation, never a fixed name.
 *
 * The installation is called "Example Research Network" and lives at https://research.example.org/. Request 42 has
 * the checked query "total"; its run of release 1 was executed on 2026-12-01 09:00 with data as of 2026-11-30.
 */
#[CoversClass(ExportPackage::class)]
final class ExportPackageTest extends TestCase
{
    private const string NAME = 'Example Research Network';
    private const string HOME = 'https://research.example.org/';
    private const string REQUEST_URL = 'https://research.example.org/requests/data/0193';

    private ExportPackage $package;

    #[\Override]
    protected function setUp(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('xlf', new XliffFileLoader());
        foreach (['en', 'de'] as $locale) {
            $translator->addResource('xlf', \dirname(__DIR__, 5).\sprintf('/translations/research+intl-icu.%s.xlf', $locale), $locale, 'research+intl-icu');
        }

        $urls = self::createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnMap([['app_default', [], UrlGeneratorInterface::ABSOLUTE_URL, self::HOME]]);

        $this->package = new ExportPackage($translator, $urls, self::NAME);
    }

    public function testTheManifestNamesTheInstallationAsSource(): void
    {
        $manifest = $this->manifest();

        self::assertSame(['name' => self::NAME, 'url' => self::HOME], $manifest['source']);
    }

    public function testTheGermanReadMeNamesTheInstallationInHeadingAndCitation(): void
    {
        $readme = $this->package->readme($this->manifest(), 'de');

        $lines = explode("\n", $readme);
        self::assertSame('Datenauszug aus Example Research Network', $lines[0]);
        self::assertContains(
            'Example Research Network (https://research.example.org/), Datenauszug zu Antrag Nr. 42, Datenstand 30. November 2026, abgerufen am 1. Dezember 2026. '.self::REQUEST_URL,
            $lines,
        );
    }

    public function testTheEnglishReadMeNamesTheInstallationInHeadingAndCitation(): void
    {
        $readme = $this->package->readme($this->manifest(), 'en');

        $lines = explode("\n", $readme);
        self::assertSame('Data extract from Example Research Network', $lines[0]);
        self::assertContains(
            'Example Research Network (https://research.example.org/), data extract for request no. 42, data as of November 30, 2026, retrieved December 1, 2026. '.self::REQUEST_URL,
            $lines,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        return $this->package->manifest(
            $this->exportRun(),
            [new ExportFile('total', '/tmp/total.csv', 1, 16, 'abc', 6)],
            ['latest_import_at' => '2026-11-30T12:00:00+01:00', 'imports' => 3, 'latest_import_id' => 7],
            new \DateTimeImmutable('2026-12-01 09:00'),
            self::REQUEST_URL,
        );
    }

    private function exportRun(): DataRequestExportRun
    {
        $applicant = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($applicant, 1);
        $request = new DataRequest($applicant, $this->content(), new \DateTimeImmutable('2026-11-30 09:00'));
        new \ReflectionProperty(DataRequest::class, 'id')->setValue($request, 42);
        $request->setMarking('approved');
        $request->addQuery('total', 'All allocations', QueryKind::Aggregated, 'SELECT 1', null, new \DateTimeImmutable('2026-11-30 10:00'))
            ->getCurrentVersion()
            ->recordCheck([], new \DateTimeImmutable('2026-11-30 10:00'));
        $release = $request->release(null, false, null, new \DateTimeImmutable('2026-12-01 08:00'));

        return $release->startExport($applicant, new \DateTimeImmutable('2026-12-01 08:30'), 'de');
    }

    private function content(): DataRequestContent
    {
        return new DataRequestContent(
            title: 'Title',
            summary: 'Summary',
            institution: 'University',
            enrichmentPlanned: false,
            purpose: 'Purpose',
            periodFrom: new \DateTimeImmutable('2024-01-01'),
            periodTo: new \DateTimeImmutable('2024-12-31'),
            population: 'All allocations',
            variables: 'Month',
            granularity: 'Month',
            recipients: 'Team',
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
