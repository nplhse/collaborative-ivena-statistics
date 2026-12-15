<?php

declare(strict_types=1);

namespace App\Allocation\Application\FreeText\Extraction;

use App\Allocation\Domain\Enum\VehiclePrefix;

/**
 * One call sign found in a free text (ADR 054). It holds only the facts of the positive list, never the text around
 * the match.
 */
final readonly class CallSignOccurrence
{
    /**
     * @param string|null $regionCode regional code in upper case, such as `MTK`, or null
     * @param string      $callSign   number groups joined by `-` without leading zeros (`3-83-1`, `3-83`),
     *                                or the digits of the compact form (`382`)
     * @param int         $position   0-based order of the call sign in the text
     */
    public function __construct(
        public ?string $regionCode,
        public string $callSign,
        public CallSignForm $form,
        public ?VehiclePrefix $writtenPrefix,
        public int $position,
    ) {
    }

    /**
     * The middle group (`83` in `3-83-1` and `3-83`), or null for the compact form.
     */
    public function middleGroup(): ?int
    {
        if (CallSignForm::COMPACT === $this->form) {
            return null;
        }

        return (int) explode('-', $this->callSign)[1];
    }
}
