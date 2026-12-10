<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Filters of the feedback statistics: one office (0 = all in scope) and a period. */
readonly class FeedbackQuery
{
    public function __construct(
        #[Assert\PositiveOrZero]
        public int $office = 0,
        #[Assert\Date]
        public string $from = '',
        #[Assert\Date]
        public string $to = '',
    ) {
    }

    public function fromDate(): ?\DateTimeImmutable
    {
        return '' === $this->from ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $this->from) ?: null);
    }

    public function toDate(): ?\DateTimeImmutable
    {
        return '' === $this->to ? null : (\DateTimeImmutable::createFromFormat('!Y-m-d', $this->to) ?: null);
    }
}
