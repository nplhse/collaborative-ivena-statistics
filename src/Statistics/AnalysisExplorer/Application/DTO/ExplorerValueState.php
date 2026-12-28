<?php

declare(strict_types=1);

namespace App\Statistics\AnalysisExplorer\Application\DTO;

/**
 * Why the Analysis Explorer shows no number (#2996). Hidden values are not here: they have their own text.
 * The values are the states of `@Statistics/_data_state.html.twig`.
 */
enum ExplorerValueState: string
{
    /** There are cases, but the value is not recorded or not computed. */
    case Missing = 'missing';
    /** There are no cases, so a rate, a mean or a share is not defined. */
    case NotApplicable = 'not_applicable';

    public function labelTranslationKey(): string
    {
        return 'stats.data_state.'.$this->value.'.label';
    }
}
