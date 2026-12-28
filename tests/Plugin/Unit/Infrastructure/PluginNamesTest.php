<?php

declare(strict_types=1);

namespace App\Tests\Plugin\Unit\Infrastructure;

use App\Plugin\Infrastructure\PluginNames;
use App\Tests\Fixtures\Plugin\HospitalNotes\HospitalNotesTestBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

final class PluginNamesTest extends TestCase
{
    public function testAnInstalledPluginHasItsDisplayNameAndARemovedOneItsKey(): void
    {
        $translator = new Translator('en');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['hospital_notes_test.plugin.name' => 'Hospital notes'], 'en', 'hospital_notes_test');
        $names = new PluginNames(['HospitalNotesTestBundle' => HospitalNotesTestBundle::class], $translator);

        self::assertSame('Hospital notes', $names->name('hospital_notes_test'));
        self::assertSame('gone_plugin', $names->name('gone_plugin'));
    }
}
