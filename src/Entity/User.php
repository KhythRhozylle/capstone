<?php

namespace App\Entity;

use App\Enum\AccountStatus;
use App\Repository\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: '`user`')]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
#[UniqueEntity(fields: ['email'], message: 'There is already an account with this email.')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $email = '';

    /** @var array<string, string> */
    #[ORM\Column]
    private array $profilePhotos = [];

    /** @var array<string, array{name?: string, email?: string, phone?: string}> */
    #[ORM\Column]
    private array $profileDetails = [];

    /** @var list<string> */
    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column]
    private string $password = '';

    #[ORM\Column(length: 120)]
    private string $firstName = '';

    #[ORM\Column(length: 120)]
    private string $lastName = '';

    #[ORM\ManyToOne]
    private ?Campus $campus = null;

    #[ORM\ManyToOne]
    private ?SasUnit $staffUnit = null;

    #[ORM\OneToOne(mappedBy: 'user', targetEntity: StudentProfile::class, cascade: ['persist', 'remove'])]
    private ?StudentProfile $studentProfile = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $lastLoginAt = null;

    /** Inactive and suspended accounts cannot sign in; open sessions end on their next request. */
    #[ORM\Column(length: 16, enumType: AccountStatus::class, options: ['default' => 'active'])]
    private AccountStatus $accountStatus = AccountStatus::Active;

    /** Why the account was suspended or deactivated (visible to administrators only). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $statusReason = null;

    /** Set for accounts created or reset by an administrator: the temporary password must be replaced first. */
    #[ORM\Column(options: ['default' => false])]
    private bool $mustChangePassword = false;

    /** Null for accounts that existed before account tracking was added. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $createdAt = null;

    /** Name of the administrator who created the account, as it was at that time. */
    #[ORM\Column(length: 180, nullable: true)]
    private ?string $createdBy = null;

    /** @var Collection<int, Notification> */
    #[ORM\OneToMany(targetEntity: Notification::class, mappedBy: 'recipient')]
    private Collection $notifications;

    public function __construct()
    {
        $this->notifications = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getProfilePhoto(string $profile): ?string
    {
        return $this->profilePhotos[$profile] ?? null;
    }

    public function setProfilePhoto(string $profile, ?string $filename): void
    {
        if (null === $filename) {
            unset($this->profilePhotos[$profile]);
        } else {
            $this->profilePhotos[$profile] = $filename;
        }
    }

    /** @return array{name?: string, email?: string, phone?: string} */
    public function getProfileDetails(string $profile): array
    {
        return $this->profileDetails[$profile] ?? [];
    }

    public function setProfileDetails(string $profile, string $name, string $email, string $phone): void
    {
        $this->profileDetails[$profile] = ['name' => $name, 'email' => $email, 'phone' => $phone];
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER';

        return array_values(array_unique($roles));
    }

    /** @param list<string> $roles */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function eraseCredentials(): void
    {
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function getFullName(): string
    {
        return trim($this->firstName.' '.$this->lastName);
    }

    public function getCampus(): ?Campus
    {
        return $this->campus;
    }

    public function setCampus(?Campus $campus): static
    {
        $this->campus = $campus;

        return $this;
    }

    public function getLastLoginAt(): ?\DateTimeImmutable
    {
        return $this->lastLoginAt;
    }

    public function recordLogin(?\DateTimeImmutable $at = null): static
    {
        $this->lastLoginAt = $at ?? new \DateTimeImmutable();

        return $this;
    }

    public function getAccountStatus(): AccountStatus
    {
        return $this->accountStatus;
    }

    public function setAccountStatus(AccountStatus $status, ?string $reason = null): static
    {
        $this->accountStatus = $status;
        $this->statusReason = AccountStatus::Active === $status ? null : $reason;

        return $this;
    }

    public function isActive(): bool
    {
        return AccountStatus::Active === $this->accountStatus;
    }

    public function getStatusReason(): ?string
    {
        return $this->statusReason;
    }

    public function mustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    public function setMustChangePassword(bool $mustChange): static
    {
        $this->mustChangePassword = $mustChange;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getCreatedBy(): ?string
    {
        return $this->createdBy;
    }

    public function markCreated(string $by, ?\DateTimeImmutable $at = null): static
    {
        $this->createdBy = $by;
        $this->createdAt = $at ?? new \DateTimeImmutable();

        return $this;
    }

    public function isAdmin(): bool
    {
        return \in_array('ROLE_ADMIN', $this->roles, true);
    }

    public function getStaffUnit(): ?SasUnit
    {
        return $this->staffUnit;
    }

    public function setStaffUnit(?SasUnit $staffUnit): static
    {
        $this->staffUnit = $staffUnit;

        return $this;
    }

    public function getStudentProfile(): ?StudentProfile
    {
        return $this->studentProfile;
    }

    public function setStudentProfile(?StudentProfile $studentProfile): static
    {
        $this->studentProfile = $studentProfile;
        if ($studentProfile instanceof StudentProfile && $studentProfile->getUser() !== $this) {
            $studentProfile->setUser($this);
        }

        return $this;
    }

    public function isStudent(): bool
    {
        return \in_array('ROLE_STUDENT', $this->getRoles(), true);
    }

    public function isStaff(): bool
    {
        return \in_array('ROLE_STAFF', $this->getRoles(), true)
            || \in_array('ROLE_GUIDANCE', $this->getRoles(), true)
            || \in_array('ROLE_DIRECTOR', $this->getRoles(), true)
            || \in_array('ROLE_VPSAS', $this->getRoles(), true)
            || \in_array('ROLE_VPSAS_SECRETARIAT', $this->getRoles(), true);
    }

    /** Roles that only the SAS office assigns; they are never granted by self-registration. */
    public const SAS_ROLES = [
        'ROLE_STAFF', 'ROLE_GUIDANCE', 'ROLE_DIRECTOR', 'ROLE_VPSAS', 'ROLE_VPSAS_SECRETARIAT', 'ROLE_UNIT_HEAD',
        'ROLE_SDS_DIRECTOR', 'ROLE_SWS_DIRECTOR', 'ROLE_ISPS_DIRECTOR', 'ROLE_PUBLICATION', 'ROLE_ADMIN',
    ];

    /** Whether the stored roles or unit put this account under the Student Affairs and Services office. */
    public function isSas(): bool
    {
        return null !== $this->staffUnit || [] !== array_intersect(self::SAS_ROLES, $this->getRoles());
    }

    /** Staff of another office or campus: registered, but not part of SAS. */
    public function isEmployee(): bool
    {
        return \in_array('ROLE_EMPLOYEE', $this->getRoles(), true) && !$this->isSas();
    }

    /** The label shown under the brand and on the profile: Student, Staff, or the SAS designation. */
    public function getRoleLabel(): string
    {
        $roles = $this->getRoles();
        $unit = $this->staffUnit?->getName();

        return match (true) {
            \in_array('ROLE_VPSAS', $roles, true) => 'Vice President for SAS',
            \in_array('ROLE_VPSAS_SECRETARIAT', $roles, true) => 'VPSAS Secretariat',
            \in_array('ROLE_SDS_DIRECTOR', $roles, true) => 'Director, SDS',
            \in_array('ROLE_SWS_DIRECTOR', $roles, true) => 'Director, SWS',
            \in_array('ROLE_ISPS_DIRECTOR', $roles, true) => 'Director, ISPS',
            \in_array('ROLE_DIRECTOR', $roles, true) => 'SAS Director',
            \in_array('ROLE_PUBLICATION', $roles, true) => 'Student Publication',
            \in_array('ROLE_UNIT_HEAD', $roles, true) => null !== $unit ? 'Unit Head, '.$unit : 'SAS Unit Head',
            \in_array('ROLE_GUIDANCE', $roles, true) => 'Guidance Counselor',
            $this->isSas() => null !== $unit ? 'SAS Staff, '.$unit : 'SAS Staff',
            $this->isEmployee() => 'Staff',
            $this->isStudent() => 'Student',
            default => 'Account holder',
        };
    }

    public function __toString(): string
    {
        return $this->getFullName() !== '' ? $this->getFullName() : $this->email;
    }
}
