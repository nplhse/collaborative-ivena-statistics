<?php

declare(strict_types=1);

namespace App\Tests\Allocation\Integration\UI\Form;

use App\Allocation\Infrastructure\Factory\IndicationNormalizedFactory;
use App\Allocation\UI\Form\OwnHospitalAllocationsExportType;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * The indication filter of the export offers only indications with a positive code (#2230: fixed rows instead of
 * random catalogue codes, which reached the skipped branch only by chance).
 */
final class OwnHospitalAllocationsExportTypeTest extends DatabaseKernelTestCase
{
    public function testTheIndicationFilterOffersOnlyIndicationsWithAPositiveCode(): void
    {
        IndicationNormalizedFactory::createOne(['code' => 321, 'name' => 'Chest pain']);
        IndicationNormalizedFactory::createOne(['code' => 0, 'name' => 'Placeholder']);

        $formFactory = self::getContainer()->get(FormFactoryInterface::class);
        $form = $formFactory->create(OwnHospitalAllocationsExportType::class);

        self::assertSame(['Chest pain' => 321], $form->get('indication')->getConfig()->getOption('choices'));
    }
}
