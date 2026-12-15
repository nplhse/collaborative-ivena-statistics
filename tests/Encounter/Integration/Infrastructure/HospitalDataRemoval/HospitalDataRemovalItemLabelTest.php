<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\Infrastructure\HospitalDataRemoval;

use App\Encounter\Contract\Plugin\EncounterHospitalDataRemoverInterface;
use App\Encounter\Infrastructure\HospitalDataRemoval\EncounterHospitalDataRemovers;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Every item an encounter plugin reports for the removal of a hospital's data has a label in English and German
 * (#2556). The data removal pages look the labels up as `hospital_data_removal.item.<plugin key>_<item>` in the
 * `allocation` domain and show the raw item key without one.
 */
final class HospitalDataRemovalItemLabelTest extends KernelTestCase
{
    public function testEveryPluginItemHasALabel(): void
    {
        $translator = self::getContainer()->get(TranslatorInterface::class);
        // The test kernel's own plugin (tests/Fixtures) is never shown to users and has no labels.
        $removers = array_filter(
            self::getContainer()->get(EncounterHospitalDataRemovers::class)->all(),
            static fn (EncounterHospitalDataRemoverInterface $remover): bool => !str_starts_with($remover::class, 'App\\Tests\\'),
        );
        self::assertNotEmpty($removers, 'the test kernel has the removers of the installed plugins');

        $missing = [];
        foreach ($removers as $remover) {
            foreach ($this->itemKeys($remover) as $item) {
                $key = 'hospital_data_removal.item.'.$item;
                foreach (['en', 'de'] as $locale) {
                    if ($key === $translator->trans($key, [], 'allocation', $locale)) {
                        $missing[] = $locale.' '.$key;
                    }
                }
            }
        }

        self::assertSame([], $missing, 'items without a label');
    }

    /**
     * @return list<string> the items as the removal pages show them, prefixed with the plugin's key
     */
    private function itemKeys(EncounterHospitalDataRemoverInterface $remover): array
    {
        // A hospital id that does not exist: the counts are zero, but every item is listed.
        $items = array_keys($remover->countForHospital(0));
        self::assertNotEmpty($items, $remover::class.' reports items');

        return array_map(static fn (string $item): string => $remover->key().'_'.$item, $items);
    }
}
