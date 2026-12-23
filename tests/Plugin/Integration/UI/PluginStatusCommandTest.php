<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\UI;

use App\Plugin\Domain\Entity\RegisteredPlugin;
use App\Plugin\Infrastructure\Repository\RegisteredPluginRepository;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:plugin:status` with the plugins of this repository (ADR 057) and the record of plugin keys (ADR 059). Which
 * states --strict refuses is in PluginStatusTest.
 */
final class PluginStatusCommandTest extends DatabaseKernelTestCase
{
    public function testShowsTheInstalledPluginWithItsSchemaAndPassesStrict(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:plugin:status'));

        $exit = $tester->execute(['--strict' => true]);

        $output = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertStringContainsString('Plugins (plugin API 1.0.0)', $output);
        self::assertStringContainsString('nplhse/cois-ed-visit', $output);
        self::assertMatchesRegularExpression('/Plugin key\s+ed_visit/', $output);
        self::assertMatchesRegularExpression('/Plugin API\s+\^1\.0 \(compatible\)/', $output);
        self::assertMatchesRegularExpression('/Encounter schemas\s+ed_visit/', $output);
    }

    public function testRecordsEachKeyWithItsPackageOnce(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:plugin:status'));
        $keys = self::getContainer()->get(RegisteredPluginRepository::class);

        $tester->execute([]);
        $firstSeen = $keys->find('ed_visit')?->getFirstSeenAt();
        $tester->execute([]);

        self::assertSame([
            'ed_visit' => 'nplhse/cois-ed-visit',
            'hospital_notes_test' => 'nplhse/collaborative-ivena-statistics',
            'inpatient_stay' => 'nplhse/collaborative-ivena-statistics',
            'minimal_test' => 'nplhse/collaborative-ivena-statistics',
        ], $this->sorted($keys->packagesByKey()));
        self::assertNotNull($firstSeen);
        self::assertEquals($firstSeen, $keys->find('ed_visit')?->getFirstSeenAt(), 'a recorded key is not written again');
    }

    public function testStoresTheDataTablesOfEachPluginAndUpdatesThem(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:plugin:status'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $stale = new RegisteredPlugin('inpatient_stay', 'nplhse/collaborative-ivena-statistics');
        $stale->recordDataTables([['table' => 'test_old']]);
        $entityManager->persist($stale);
        $entityManager->flush();

        $tester->execute([]);
        $entityManager->clear();

        $plugins = self::getContainer()->get(RegisteredPluginRepository::class);
        self::assertSame(['test_inpatient_stay', 'test_visit'], array_column($plugins->find('inpatient_stay')?->getDataTables() ?? [], 'table'));
        self::assertContains('ed_visit', array_column($plugins->find('ed_visit')?->getDataTables() ?? [], 'table'));
    }

    public function testStrictRefusesAKeyRecordedForAnotherPackageAndKeepsTheRecord(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:plugin:status'));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $old = new RegisteredPlugin('ed_visit', 'acme/old-ed-plugin');
        $old->recordDataTables([['table' => 'acme_visit']]);
        $entityManager->persist($old);
        $entityManager->flush();

        $exit = $tester->execute(['--strict' => true]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString(
            'The plugin key "ed_visit" of nplhse/cois-ed-visit belongs to acme/old-ed-plugin.',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
        self::assertSame('acme/old-ed-plugin', self::getContainer()->get(RegisteredPluginRepository::class)->packagesByKey()['ed_visit']);
        $entityManager->clear();
        self::assertSame([['table' => 'acme_visit']], self::getContainer()->get(RegisteredPluginRepository::class)->find('ed_visit')?->getDataTables(), 'the record of the other package keeps its list');
    }

    /**
     * @param array<string, string> $packages
     *
     * @return array<string, string>
     */
    private function sorted(array $packages): array
    {
        ksort($packages);

        return $packages;
    }
}
