<?php

namespace App\Security;

use App\Entity\User;
use App\Service\AnnouncementAccess;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

class AnnouncementVoter extends Voter
{
    public const ACCESS = 'ANNOUNCEMENT_ACCESS';
    public const PUBLISH = 'ANNOUNCEMENT_PUBLISH';
    public const PUBLISH_OFFICES = 'ANNOUNCEMENT_PUBLISH_OFFICES';

    public function __construct(private readonly AnnouncementAccess $access)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::ACCESS, self::PUBLISH, self::PUBLISH_OFFICES], true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        return match ($attribute) {
            self::ACCESS => $this->access->canRead($user),
            self::PUBLISH => $this->access->canPublish($user),
            self::PUBLISH_OFFICES => $this->access->canPublishOffices($user),
        };
    }
}
