<?php

declare(strict_types=1);

namespace App\Tests\Acceptance\Data;

use App\Allocation\Domain\Entity\Hospital;
use App\Allocation\Infrastructure\Factory\AssignmentFactory;
use App\Allocation\Infrastructure\Factory\DepartmentFactory;
use App\Allocation\Infrastructure\Factory\DispatchAreaFactory;
use App\Allocation\Infrastructure\Factory\HospitalFactory;
use App\Allocation\Infrastructure\Factory\IndicationRawFactory;
use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Allocation\Infrastructure\Factory\OccasionFactory;
use App\Allocation\Infrastructure\Factory\SpecialityFactory;
use App\Allocation\Infrastructure\Factory\StateFactory;
use App\Import\Domain\Entity\Import;
use App\User\Domain\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Zenstruck\Browser\KernelBrowser;

/**
 * The hospital "KH Test" of the import fixtures with the catalog entries their rows use, and the upload through the
 * import form.
 */
trait ArrangesHospitalWithCatalog
{
    /** @var list<string> */
    private array $storedFiles = [];

    #[\PHPUnit\Framework\Attributes\After]
    protected function removeStoredFiles(): void
    {
        foreach ($this->storedFiles as $file) {
            @unlink(\dirname(__DIR__, 3).'/'.$file);
        }
    }

    private function hospitalOwnedBy(string $username): Hospital
    {
        $owner = UserFactory::new()->asParticipant()->create(['username' => $username, 'isVerified' => true]);
        $state = StateFactory::createOne(['name' => 'Hessen']);
        $hospital = HospitalFactory::createOne([
            'name' => 'KH Test',
            'owner' => $owner,
            'state' => $state,
            'dispatchArea' => DispatchAreaFactory::createOne(['name' => 'Test Area', 'state' => $state]),
        ]);

        SpecialityFactory::createOne(['name' => 'Innere Medizin']);
        DepartmentFactory::createOne(['name' => 'Kardiologie']);
        foreach (['Patient', 'RD', 'ZLST'] as $name) {
            AssignmentFactory::createOne(['name' => $name]);
        }
        foreach (['aus Arztpraxis', 'Häuslicher Einsatz', 'Öffentlicher Raum'] as $name) {
            OccasionFactory::createOne(['name' => $name]);
        }
        InfectionFactory::createOne(['name' => 'Noro']);
        IndicationRawFactory::createOne(['name' => 'Test Indication', 'code' => 123, 'hash' => '070f5e78cc3ce4b3c3378aeaa0a304a4']);

        return $hospital;
    }

    /**
     * Uploads a file of `tests/Acceptance/fixtures/` as the signed-in owner; the first upload for a hospital confirms
     * the authority to upload. The import runs synchronously in the test environment. The stored file is removed
     * after the test.
     */
    private function upload(KernelBrowser $browser, Hospital $hospital, string $name, string $type, string $fixture, bool $confirmAuthority = true): Import
    {
        $browser
            ->visit('/import/new')
            ->fillField('import_create[name]', $name)
            ->selectField('import_create[hospital]', (string) $hospital->getId())
            ->selectField('import_create[type]', $type)
        ;
        if ($confirmAuthority) {
            $browser->checkField('import_create[uploadAuthority]');
        }
        $browser
            ->attachFile('import_create[file]', __DIR__.'/../fixtures/'.$fixture)
            ->click('import_create[submit]')
            ->assertSee('New Import has been created successfully!')
        ;

        $import = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Import::class)->findOneBy(['name' => $name]);
        self::assertInstanceOf(Import::class, $import);
        // Stored relative to the project directory.
        $this->storedFiles[] = (string) $import->getFilePath();

        return $import;
    }
}
