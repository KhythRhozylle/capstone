<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** The page of the Activity logs list (optional, from the query string). */
readonly class ActivityQuery
{
    public function __construct(
        #[Assert\Positive]
        public int $page = 1,
    ) {
    }
}
