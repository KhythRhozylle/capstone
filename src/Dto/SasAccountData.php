<?php

namespace App\Dto;

use App\Entity\Campus;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\SasPosition;
use Symfony\Component\Validator\Constraints as Assert;

/** What an administrator enters when adding or editing an SAS account. */
class SasAccountData
{
    #[Assert\NotBlank(message: 'Enter the first name.', normalizer: 'trim')]
    #[Assert\Length(max: 120)]
    public string $firstName = '';

    #[Assert\Length(max: 120)]
    public string $lastName = '';

    #[Assert\NotBlank(message: 'Enter the email address.', normalizer: 'trim')]
    #[Assert\Email(message: 'Enter a valid email address.')]
    #[Assert\Length(max: 180)]
    public string $email = '';

    #[Assert\NotNull(message: 'Choose the campus.')]
    public ?Campus $campus = null;

    #[Assert\NotNull(message: 'Choose the office.')]
    public ?SasUnit $unit = null;

    #[Assert\NotNull(message: 'Choose the position.')]
    public ?SasPosition $position = null;

    public bool $admin = false;

    public AccountStatus $status = AccountStatus::Active;

    /** Optional on creation: left blank, a temporary password is generated. Never filled in when editing. */
    #[Assert\Length(min: 10, max: 4096, minMessage: 'Temporary passwords need at least {{ limit }} characters.')]
    public ?string $temporaryPassword = null;

    /** Brings an existing self-registered (non-SAS) employee account into SAS instead of creating a duplicate. */
    public bool $adoptExisting = false;

    public static function fromUser(User $user, ?SasPosition $position, ?SasUnit $unit): self
    {
        $data = new self();
        $data->firstName = $user->getFirstName();
        $data->lastName = $user->getLastName();
        $data->email = $user->getEmail();
        $data->campus = $user->getCampus();
        $data->unit = $unit;
        $data->position = $position;
        $data->admin = $user->isAdmin();
        $data->status = $user->getAccountStatus();

        return $data;
    }
}
