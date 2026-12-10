<?php

namespace App\Service;

use App\Entity\Announcement;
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

    /**
     * Only the person who posted an announcement may edit or delete it: the same account and, on the shared VPSAS
     * account, the same profile. Announcements posted before profiles were recorded stay with the account.
     */
    public function canManage(User $user, Announcement $announcement): bool
    {
        if (!$this->canRead($user) || $announcement->getPublishedBy()->getId() !== $user->getId()) {
            return false;
        }
        if (null === $announcement->getAuthorProfile() || !$this->profiles->supports($user)) {
            return true;
        }

        return $this->profiles->current($user)->value === $announcement->getAuthorProfile();
    }

    public function canPublishScope(User $user, AnnouncementScope $scope): bool
    {
        return in_array($scope, $this->allowedScopes($user), true);
    }
}
