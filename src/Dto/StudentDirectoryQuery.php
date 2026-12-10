<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

readonly class StudentDirectoryQuery
{
    public function __construct(
        #[Assert\Length(max: 120)]
        public string $q = '',
        #[Assert\Range(min: 1, max: 1_000_000)]
        public int $page = 1,
    ) {
    }
}
