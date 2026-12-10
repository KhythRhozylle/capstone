<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Search, filters, sorting and page of the User Management list (all optional, from the query string). */
readonly class SasAccountQuery
{
    public const SORTS = ['name', 'created', 'last_login'];
    /** SAS staff (managed here), staff outside SAS and students (both register themselves). */
    public const CATEGORIES = ['sas', 'employees', 'students'];

    public function __construct(
        #[Assert\Choice(choices: self::CATEGORIES)]
        public string $category = 'sas',
        #[Assert\Length(max: 120)]
        public string $q = '',
        /** A directorate code, or "VPSAS" for the Office of the VPSAS. */
        #[Assert\Length(max: 20)]
        public string $directorate = '',
        #[Assert\PositiveOrZero]
        public int $office = 0,
        #[Assert\Length(max: 20)]
        public string $position = '',
        #[Assert\Choice(choices: ['', 'active', 'inactive', 'suspended', 'admin'])]
        public string $status = '',
        #[Assert\Choice(choices: self::SORTS)]
        public string $sort = 'name',
        #[Assert\Positive]
        public int $page = 1,
    ) {
    }
}
