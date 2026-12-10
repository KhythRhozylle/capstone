<?php

namespace App\Dto;

use App\Entity\OfficeDocumentSheet;
use Symfony\Component\Validator\Constraints as Assert;

/** The colour picked for a register page; empty clears it. */
readonly class DocumentSheetColor
{
    public function __construct(
        #[Assert\Choice(choices: [...OfficeDocumentSheet::COLOR_VALUES, ''], message: 'Choose one of the listed colours.')]
        public string $color = '',
    ) {
    }
}
