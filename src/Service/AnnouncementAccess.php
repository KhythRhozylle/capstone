<?php

namespace App\Service;

use App\Entity\User;
use App\Enum\AnnouncementScope;
use App\Enum\OfficeProfile;

class AnnouncementAccess
{
    public function __construct(private readonly OfficeProfileContext $profiles)
    {
    }

    public function isPublication(User $user): bool
    {
        return in_array('ROLE_PUBLICATION', $user->getRoles(), true);
    }

    public function isOffice(User $user): bool
    {
        return !$this->isPublication($user) && !$user->isStudent()
            && ($user->isStaff() || null !== StaffWorkspace::directorateCode($user) || in_array('ROLE_UNIT_HEAD', $user->getRoles(), true));
    }

    public function canRead(User $user): bool
    {
        return $this->isOffice($user) || $this->isPublication($user);
    }

    public function canPublishOffices(User $user): bool
    {
        if (!$this->isOffice($user)) {
            return false;
        }

        return null !== StaffWorkspace::directorateCode($user)
            || ($this->profiles->supports($user) && OfficeProfile::Cesar === $this->profiles->current($user));
    }

    public function canPublish(User $user): bool
    {
        return $this->isPublication($user) || $this->canPublishOffices($user);
    }

    /** @return list<AnnouncementScope> */
    public function allowedScopes(User $user): array
    {
        if ($this->canPublishOffices($user)) {
            return AnnouncementScope::cases();
        }

        return $this->isPublication($user) ? [AnnouncementScope::University, AnnouncementScope::Campus] : [];
    }

    public function canPublishScope(User $user, AnnouncementScope $scope): bool
    {
        return in_array($scope, $this->allowedScopes($user), true);
    }
}
