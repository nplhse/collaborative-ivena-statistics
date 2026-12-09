<?php

declare(strict_types=1);

namespace App\Shared\UI\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Hospital selection on the entry page of a tool that works per hospital (#1402): an intro, then one link per
 * hospital or a note when the user may open none.
 */
#[AsTwigComponent(name: 'ToolHospitalList', template: '@Shared/components/ToolHospitalList.html.twig')]
final class ToolHospitalList
{
    /**
     * Hospital names by id, in display order.
     *
     * @var array<int|string, string>
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ToolHospitalList.html.twig.
     */
    public array $hospitals = [];

    /**
     * Route of the hospital page; it gets the hospital id as `id`.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ToolHospitalList.html.twig.
     */
    public string $route = '';

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ToolHospitalList.html.twig. */
    public string $intro = '';

    /** @psalm-suppress PossiblyUnusedProperty Consumed by ToolHospitalList.html.twig. */
    public string $emptyMessage = '';

    /**
     * Prefix of the `data-test` hooks: `{testId}-hospitals` on the list, `{testId}-no-hospitals` on the note.
     *
     * @psalm-suppress PossiblyUnusedProperty Consumed by ToolHospitalList.html.twig.
     */
    public ?string $testId = null;
}
