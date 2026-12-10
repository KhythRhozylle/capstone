<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** The name typed when adding or renaming a register page. */
readonly class DocumentSheetName
{
    public function __construct(
        #[Assert\NotBlank(message: 'Enter a page name.', normalizer: 'trim')]
        #[Assert\Length(max: 80, maxMessage: 'Page names can be up to {{ limit }} characters.', normalizer: 'trim')]
        public string $name = '',
    ) {
    }
}
