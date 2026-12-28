<?php

declare(strict_types=1);

namespace App\Statistics\UI\Twig\Components;

use App\Statistics\Application\CellSuppression\CellSuppressionLabel;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * A value of a table or list that may be hidden by the small-cell rule (#3329): a symbol with the reason as tooltip, on
 * paper the text. Any other text is shown as it is.
 */
#[AsTwigComponent(name: 'Statistics:HiddenValue', template: '@Statistics/components/HiddenValue.html.twig')]
final class HiddenValue
{
    /** The text of CellSuppressionLabel, or an ordinary value. */
    public string $text = '';

    /** Prints the short form ("< 3 KH") where the text has one, for wide tables (#3148). */
    public bool $shortInPrint = false;

    /** Replaces the text on paper, for a column where it would be misread: "< 10" below "Share". */
    public ?string $printText = null;

    public function __construct(
        private readonly CellSuppressionLabel $cellSuppressionLabel,
    ) {
    }

    public function getExplanation(): ?string
    {
        return $this->cellSuppressionLabel->explanation($this->text);
    }

    public function getTextOnPaper(): string
    {
        if (null !== $this->printText) {
            return $this->printText;
        }

        return $this->shortInPrint ? $this->cellSuppressionLabel->shortForm($this->text) ?? $this->text : $this->text;
    }
}
