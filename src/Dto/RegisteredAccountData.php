<?php

namespace App\Dto;

use App\Entity\Campus;
use App\Entity\User;
use Symfony\Component\Validator\Constraints as Assert;

/** What an administrator may correct on a self-registered account (staff outside SAS, or a student). */
class RegisteredAccountData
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

    public ?Campus $campus = null;

    // Student accounts only.
    #[Assert\NotBlank(message: 'Enter the student number.', normalizer: 'trim', groups: ['student'])]
    #[Assert\Length(max: 32)]
    public ?string $studentNumber = null;

    #[Assert\NotBlank(message: 'Enter the program.', normalizer: 'trim', groups: ['student'])]
    #[Assert\Length(max: 180)]
    public ?string $program = null;

    #[Assert\NotBlank(message: 'Enter the college.', normalizer: 'trim', groups: ['student'])]
    #[Assert\Length(max: 180)]
    public ?string $college = null;

    #[Assert\NotBlank(message: 'Enter the year level.', normalizer: 'trim', groups: ['student'])]
    #[Assert\Length(max: 32)]
    public ?string $yearLevel = null;

    public static function fromUser(User $user): self
    {
        $data = new self();
        $data->firstName = $user->getFirstName();
        $data->lastName = $user->getLastName();
        $data->email = $user->getEmail();
        $data->campus = $user->getCampus();
        if (null !== $profile = $user->getStudentProfile()) {
            $data->studentNumber = $profile->getStudentNumber();
            $data->program = $profile->getProgram();
            $data->college = $profile->getCollege();
            $data->yearLevel = $profile->getYearLevel();
        }

        return $data;
    }
}
