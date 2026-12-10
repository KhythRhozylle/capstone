<?php

namespace App\Service;

use App\Dto\RegisteredAccountData;
use App\Dto\SasAccountData;
use App\Entity\AccountAuditLog;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Enum\AccountStatus;
use App\Enum\SasPosition;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Creates and changes SAS staff accounts for the VPSAS administrators, and lets them correct, reset, deactivate
 * or delete self-registered accounts (staff outside SAS and students). Every change is checked against the
 * safeguards below and written to the audit log in the same transaction.
 *
 * Safeguards: the shared VPSAS office account is managed from its own profile page; administrators cannot lock
 * themselves out; the last active administrator always stays; one active Director per directorate and one active
 * Unit Head per unit; accounts with history are deactivated, never deleted.
 */
class SasAccounts
{
    private const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';

    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly UserRepository $users,
        private readonly SasPositions $positions,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly AccountAudit $audit,
        private readonly AccountUsage $usage,
        private readonly OfficeProfileContext $profiles,
    ) {
    }

    /**
     * @return array{user: User, password: ?string} the temporary password, when one was set (shown to the admin once)
     *
     * @throws AccountChangeRejected
     */
    public function create(SasAccountData $data, User $actor): array
    {
        $email = self::normalizeEmail($data->email);
        $existing = $this->users->findOneByEmailInsensitive($email);
        $this->assertPositionFits($data, $existing);
        if (null !== $existing) {
            if ($existing->isSas()) {
                throw new AccountChangeRejected('This email already has an SAS account. Open it from the list to change it.');
            }
            if ($existing->isStudent() || null !== $existing->getStudentProfile()) {
                throw new AccountChangeRejected('This email belongs to a student account and cannot be made an SAS staff account.');
            }
            if (!$data->adoptExisting) {
                throw new AccountChangeRejected('This email is already registered as an employee account outside SAS. Tick "Bring this existing account into SAS" to give it this SAS position instead of creating a new account.', adoptable: true);
            }
        }

        return $this->manager->wrapInTransaction(function () use ($data, $actor, $email, $existing): array {
            $user = $existing ?? new User();
            $password = null;
            if (null === $existing) {
                $password = '' !== trim((string) $data->temporaryPassword) ? (string) $data->temporaryPassword : self::generatePassword();
                $user->setEmail($email);
                $user->setPassword($this->hasher->hashPassword($user, $password));
                $user->setMustChangePassword(true);
                $user->markCreated($this->profiles->actorName($actor));
                $this->manager->persist($user);
            }
            $user->setFirstName(trim($data->firstName))->setLastName(trim($data->lastName))->setCampus($data->campus);
            $this->positions->apply($user, $data->position, $data->unit);
            $this->setAdmin($user, $data->admin);
            $user->setAccountStatus($data->status);
            $this->manager->flush();
            $this->audit->record(AccountAuditLog::CREATED, $user, null === $existing
                ? sprintf('Created as %s, %s.', $data->position->label(), $data->unit->getName())
                : sprintf('Existing employee account brought into SAS as %s, %s.', $data->position->label(), $data->unit->getName()), [
                    'position' => [null, $data->position->label()],
                    'office' => [null, $data->unit->getName()],
                    'administrator' => [null, $data->admin ? 'Yes' : 'No'],
                    'status' => [null, $data->status->label()],
                ], $actor);
            $this->manager->flush();

            return ['user' => $user, 'password' => $password];
        });
    }

    /** @throws AccountChangeRejected */
    public function update(User $user, SasAccountData $data, User $actor): void
    {
        $this->assertManageable($user, $actor, allowSelf: true);
        $this->assertPositionFits($data, $user);
        $email = self::normalizeEmail($data->email);
        $other = $this->users->findOneByEmailInsensitive($email);
        if (null !== $other && $other->getId() !== $user->getId()) {
            throw new AccountChangeRejected('Another account already uses this email address.');
        }
        $before = $this->snapshot($user);
        $self = $user->getId() === $actor->getId();
        if ($self && ($before['position'] !== $data->position->label() || $before['office'] !== $data->unit->getName() || ($user->isAdmin() && !$data->admin))) {
            throw new AccountChangeRejected('You cannot change your own position, office or administrator access. Ask another administrator.');
        }
        if ($user->isAdmin() && !$data->admin) {
            $this->assertAnotherActiveAdmin($user);
        }

        $this->manager->wrapInTransaction(function () use ($user, $data, $actor, $email, $before): void {
            $user->setFirstName(trim($data->firstName))->setLastName(trim($data->lastName))->setEmail($email)->setCampus($data->campus);
            $this->positions->apply($user, $data->position, $data->unit);
            $this->setAdmin($user, $data->admin);
            $changes = [];
            foreach ($this->snapshot($user) as $field => $value) {
                if ($before[$field] !== $value) {
                    $changes[$field] = [$before[$field], $value];
                }
            }
            if ([] !== $changes) {
                $this->audit->record(AccountAuditLog::UPDATED, $user, 'Changed '.implode(', ', array_keys($changes)).'.', $changes, $actor);
            }
            $this->manager->flush();
        });
    }

    /**
     * Corrects the details of a self-registered account (staff outside SAS or a student). Roles are never changed
     * here: bringing an employee into SAS is done with "Add SAS account".
     *
     * @throws AccountChangeRejected
     */
    public function updateRegistered(User $user, RegisteredAccountData $data, User $actor): void
    {
        if ($user->isSas()) {
            throw new AccountChangeRejected('SAS staff accounts are edited with their office and position.');
        }
        $this->assertManageable($user, $actor);
        $email = self::normalizeEmail($data->email);
        $other = $this->users->findOneByEmailInsensitive($email);
        if (null !== $other && $other->getId() !== $user->getId()) {
            throw new AccountChangeRejected('Another account already uses this email address.');
        }
        $profile = $user->getStudentProfile();
        if (null !== $profile) {
            $number = trim((string) $data->studentNumber);
            $holder = $this->manager->getRepository(StudentProfile::class)->findOneBy(['studentNumber' => $number]);
            if (null !== $holder && $holder->getId() !== $profile->getId()) {
                throw new AccountChangeRejected('Another student already uses this student number.');
            }
        }
        $before = $this->registeredSnapshot($user);
        $this->manager->wrapInTransaction(function () use ($user, $data, $actor, $email, $profile, $before): void {
            $user->setFirstName(trim($data->firstName))->setLastName(trim($data->lastName))->setEmail($email)->setCampus($data->campus);
            $profile?->setStudentNumber(trim((string) $data->studentNumber))->setProgram(trim((string) $data->program))->setCollege(trim((string) $data->college))->setYearLevel(trim((string) $data->yearLevel));
            $changes = [];
            foreach ($this->registeredSnapshot($user) as $field => $value) {
                if ($before[$field] !== $value) {
                    $changes[$field] = [$before[$field], $value];
                }
            }
            if ([] !== $changes) {
                $this->audit->record(AccountAuditLog::UPDATED, $user, 'Changed '.implode(', ', array_keys($changes)).'.', $changes, $actor);
            }
            $this->manager->flush();
        });
    }

    /** @throws AccountChangeRejected */
    public function changeStatus(User $user, AccountStatus $status, ?string $reason, User $actor): void
    {
        $this->assertManageable($user, $actor);
        $reason = null === $reason ? null : trim($reason);
        if (AccountStatus::Suspended === $status && ('' === (string) $reason)) {
            throw new AccountChangeRejected('Enter the reason for suspending this account.');
        }
        if (mb_strlen((string) $reason) > 255) {
            throw new AccountChangeRejected('Keep the reason under 255 characters.');
        }
        if ($user->getAccountStatus() === $status) {
            return;
        }
        if ($user->isAdmin() && AccountStatus::Active !== $status) {
            $this->assertAnotherActiveAdmin($user);
        }
        if (AccountStatus::Active === $status) {
            // Reactivating must not create a second active Director or Unit Head.
            $held = $this->positions->describe($user);
            if (null !== $held['position'] && null !== $held['unit']) {
                $this->assertNoOtherHolder($held['position'], $held['unit'], $user);
            }
        }
        $this->manager->wrapInTransaction(function () use ($user, $status, $reason, $actor): void {
            $previous = $user->getAccountStatus();
            $user->setAccountStatus($status, $reason ?: null);
            $this->audit->record(AccountAuditLog::STATUS_CHANGED, $user, $status->label().($reason ? ': '.$reason : '.'), ['status' => [$previous->label(), $status->label()]], $actor);
            $this->manager->flush();
        });
    }

    /**
     * Replaces the password with a new temporary one that must be changed at the next sign-in.
     *
     * @throws AccountChangeRejected
     */
    public function resetPassword(User $user, User $actor): string
    {
        $this->assertManageable($user, $actor);
        $password = self::generatePassword();
        $this->manager->wrapInTransaction(function () use ($user, $password, $actor): void {
            $user->setPassword($this->hasher->hashPassword($user, $password));
            $user->setMustChangePassword(true);
            $this->audit->record(AccountAuditLog::PASSWORD_RESET, $user, 'Temporary password issued; it must be changed at the next sign-in.', [], $actor);
            $this->manager->flush();
        });

        return $password;
    }

    /**
     * Deletes an account that was never used. Accounts with history must be deactivated instead.
     *
     * @throws AccountChangeRejected
     */
    public function delete(User $user, User $actor): void
    {
        $this->assertManageable($user, $actor);
        if ($this->usage->isUsed($user)) {
            throw new AccountChangeRejected('This account has already been used, so it cannot be deleted. Deactivate it instead; its history stays.');
        }
        if ($user->isAdmin()) {
            $this->assertAnotherActiveAdmin($user);
        }
        $this->manager->wrapInTransaction(function () use ($user, $actor): void {
            $this->audit->record(AccountAuditLog::DELETED, $user, 'Unused account deleted.', [], $actor, AccountAudit::label($user));
            $this->manager->remove($user);
            $this->manager->flush();
        });
    }

    public function canDelete(User $user): bool
    {
        return !$this->usage->isUsed($user);
    }

    /** The shared VPSAS office account (Cesar, Dianne and Mark) is changed from its own profile page only. */
    public function isOfficeAccount(User $user): bool
    {
        return $this->profiles->supports($user) || \in_array('ROLE_VPSAS', $user->getRoles(), true);
    }

    public static function generatePassword(int $length = 14): string
    {
        $alphabet = self::PASSWORD_ALPHABET;
        $password = '';
        for ($i = 0; $i < $length - 2; ++$i) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        // Always one digit and one symbol so it passes the password rules.
        return $password.random_int(2, 9).'!@#$%&*?'[random_int(0, 7)];
    }

    private function assertManageable(User $user, User $actor, bool $allowSelf = false): void
    {
        if ($this->isOfficeAccount($user)) {
            throw new AccountChangeRejected('The shared VPSAS office account is managed from its own profile page.');
        }
        if (!$allowSelf && $user->getId() === $actor->getId()) {
            throw new AccountChangeRejected('You cannot change the status, password or existence of your own account here.');
        }
    }

    private function assertPositionFits(SasAccountData $data, ?User $current): void
    {
        $position = $data->position;
        $unit = $data->unit;
        if (null === $position || null === $unit || !$position->isAssignable()) {
            throw new AccountChangeRejected('Choose a position that can be assigned.');
        }
        if (!\in_array($position, $this->positions->positionsFor($unit), true)) {
            throw new AccountChangeRejected(sprintf('%s is not a position in %s.', $position->label(), $unit->getName()));
        }
        // Inactive or suspended holders never block anyone, and are not blocked themselves.
        if (AccountStatus::Active === $data->status) {
            $this->assertNoOtherHolder($position, $unit, $current);
        }
    }

    private function assertNoOtherHolder(SasPosition $position, \App\Entity\SasUnit $unit, ?User $current): void
    {
        if (!$position->isSingleHolder()) {
            return;
        }
        foreach ($this->users->findSasAccounts() as $holder) {
            if ($holder->getId() === $current?->getId() || !$holder->isActive()) {
                continue;
            }
            $held = $this->positions->describe($holder);
            if ($held['position'] === $position && $held['unit']?->getId() === $unit->getId()) {
                throw new AccountChangeRejected(sprintf('%s is already the active %s of %s. Deactivate or reassign that account first.', $holder->getFullName() ?: $holder->getEmail(), $position->label(), $unit->getName()));
            }
        }
    }

    private function assertAnotherActiveAdmin(User $leaving): void
    {
        foreach ($this->users->findByRole('ROLE_ADMIN') as $admin) {
            if ($admin->getId() !== $leaving->getId() && $admin->isActive()) {
                return;
            }
        }
        throw new AccountChangeRejected('This is the last active administrator. Make another account an administrator first.');
    }

    private function setAdmin(User $user, bool $admin): void
    {
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_ADMIN', 'ROLE_USER']));
        $user->setRoles($admin ? [...$roles, 'ROLE_ADMIN'] : $roles);
    }

    /** @return array<string, string> */
    private function snapshot(User $user): array
    {
        $held = $this->positions->describe($user);

        return [
            'name' => trim($user->getFullName()),
            'email' => $user->getEmail(),
            'campus' => (string) $user->getCampus()?->getName(),
            'position' => (string) $held['position']?->label(),
            'office' => (string) $held['unit']?->getName(),
            'administrator' => $user->isAdmin() ? 'Yes' : 'No',
        ];
    }

    /** @return array<string, string> */
    private function registeredSnapshot(User $user): array
    {
        $profile = $user->getStudentProfile();

        return [
            'name' => trim($user->getFullName()),
            'email' => $user->getEmail(),
            'campus' => (string) $user->getCampus()?->getName(),
        ] + (null === $profile ? [] : [
            'student number' => $profile->getStudentNumber(),
            'program' => $profile->getProgram(),
            'college' => $profile->getCollege(),
            'year level' => $profile->getYearLevel(),
        ]);
    }

    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
