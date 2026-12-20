<?php

declare(strict_types=1);

namespace App\Tests\Encounter\Integration\UI\Import;

use App\Encounter\Domain\Entity\EncounterImport;
use App\Encounter\Domain\Enum\EncounterGrantAction;
use App\Encounter\UI\Import\EncounterImportTypeExtension;
use App\Tests\Support\Encounter\EncounterDataFixtures;
use App\Tests\Support\Encounter\EncounterTestFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * An encounter import needs UPLOAD for the plugin of its schema (#2900): a stay import of the test bundle
 * (plugin `inpatient_stay`).
 */
#[ResetDatabase]
final class EncounterImportPluginAccessTest extends KernelTestCase
{
    use EncounterDataFixtures;
    use EncounterTestFixtures;

    /**
     * @return iterable<string, array{string|null, bool}>
     */
    public static function grants(): iterable
    {
        yield 'upload for all plugins' => [null, true];
        yield 'upload for the plugin of the schema' => ['inpatient_stay', true];
        yield 'upload for another plugin' => ['ed_visit', false];
    }

    #[DataProvider('grants')]
    public function testTheImportNeedsUploadForThePluginOfItsSchema(?string $pluginKey, bool $expected): void
    {
        self::bootKernel();
        $hospital = $this->hospital($this->user());
        $uploader = $this->user();
        $this->hospitalGrant($hospital, $uploader);
        $this->encounterGrant($hospital, $uploader, [EncounterGrantAction::Upload], $pluginKey);
        $import = $this->encounterImport($hospital, 'stays');
        $em = $this->encounterEntityManager();
        $em->persist(new EncounterImport($import, 'inpatient_stay', 1, $uploader, new \DateTimeImmutable('2026-11-01 10:00')));
        $em->flush();

        $allowed = self::getContainer()->get(EncounterImportTypeExtension::class)
            ->vote('VIEW', $import, new UsernamePasswordToken($uploader, 'main', $uploader->getRoles()));

        self::assertSame($expected, $allowed);
    }
}
