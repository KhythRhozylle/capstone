<?php

namespace App\Dto;

use App\Entity\SasUnit;
use Symfony\Component\Validator\Constraints as Assert;

/** Feedback about an SAS office's service in general: the office, the answers and an optional comment. */
class OfficeFeedbackData
{
    #[Assert\NotNull(message: 'Choose the SAS office you are rating.')]
    public ?SasUnit $unit = null;

    /** @var array<string, int|null> */
    public array $answers = [];

    #[Assert\Length(max: 1000)]
    public ?string $comment = null;

    /** Hide the sender's name from the office. */
    public bool $anonymous = false;
}
