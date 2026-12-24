<?php

declare(strict_types=1);

namespace App\Tests\Statistics\Integration\UI\Http\Controller;

use App\Allocation\Infrastructure\Factory\InfectionFactory;
use App\Statistics\UI\Http\Controller\StatisticsFilterDrawerViewModelFactory;
use App\Tests\Support\Foundry\DatabaseKernelTestCase;
use App\User\Domain\Factory\UserFactory;
use Symfony\Component\HttpFoundation\Request;

final class StatisticsFilterDrawerViewModelFactoryTest extends DatabaseKernelTestCase
{
    /**
     * Four values in the URL; speciality is hidden on the page (#1041), so three filters are active and get a badge.
     * Badges are sorted by their label.
     */
    public function testAHiddenKeyIsNeitherCountedNorShownAsABadge(): void
    {
        $viewModel = $this->create(['urgency' => '1', 'speciality' => '5', 'infection' => 'MRSA', 'requiresResus' => '1'], ['speciality']);

        self::assertSame(3, $viewModel['activeCount']);
        self::assertSame('', $viewModel['values']['speciality']);
        self::assertSame('1', $viewModel['values']['urgency']);
        self::assertSame(['speciality'], $viewModel['hiddenKeys']);
        self::assertSame([
            ['label' => 'Infection', 'value' => 'MRSA'],
            ['label' => 'Resuscitation room requested', 'value' => 'Yes'],
            ['label' => 'Urgency', 'value' => 'SC1 (Emergency care)'],
        ], $viewModel['badges']);
    }

    /**
     * Urgency labels come from the allocation domain; infections are listed by name.
     */
    public function testChoicesForUrgencyAndInfection(): void
    {
        $viewModel = $this->create(['urgency' => '2']);

        self::assertSame([1 => 'SC1 (Emergency care)', 2 => 'SC2 (Inpatient care)', 3 => 'SC3 (Outpatient care)'], $viewModel['choices']['urgency']);
        self::assertSame(['Covid', 'MRSA'], array_values($viewModel['choices']['infection']));
        self::assertSame([['label' => 'Urgency', 'value' => 'SC2 (Inpatient care)']], $viewModel['badges']);
        self::assertSame(1, $viewModel['activeCount']);
        self::assertSame([], $viewModel['hiddenKeys']);
    }

    /**
     * @param array<string, string> $query      'MRSA' as the infection value is replaced by its id
     * @param list<string>          $hiddenKeys
     *
     * @return array<string, mixed>
     */
    private function create(array $query, array $hiddenKeys = []): array
    {
        self::bootKernel();
        // The catalog factories pick an existing user as the creator.
        UserFactory::createOne();
        $mrsa = InfectionFactory::createOne(['name' => 'MRSA']);
        InfectionFactory::createOne(['name' => 'Covid']);
        if ('MRSA' === ($query['infection'] ?? null)) {
            $query['infection'] = (string) $mrsa->getId();
        }
        $request = new Request($query);
        $request->setLocale('en');

        return self::getContainer()->get(StatisticsFilterDrawerViewModelFactory::class)->create($request, $hiddenKeys);
    }
}
