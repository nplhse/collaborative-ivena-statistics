<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Integration\UI;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `app:plugin:status` with the plugins of this repository (ADR 057). Which states --strict refuses is in
 * PluginStatusTest.
 */
final class PluginStatusCommandTest extends KernelTestCase
{
    public function testShowsTheInstalledPluginWithItsSchemaAndPassesStrict(): void
    {
        $tester = new CommandTester(new Application(self::bootKernel())->find('app:plugin:status'));

        $exit = $tester->execute(['--strict' => true]);

        $output = $tester->getDisplay();
        self::assertSame(Command::SUCCESS, $exit, $output);
        self::assertStringContainsString('Plugins (plugin API 1.0.0)', $output);
        self::assertStringContainsString('nplhse/cois-ed-visit', $output);
        self::assertMatchesRegularExpression('/Plugin API\s+\^1\.0 \(compatible\)/', $output);
        self::assertMatchesRegularExpression('/Encounter schemas\s+ed_visit/', $output);
    }
}
