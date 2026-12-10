<?php

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;

/**
 * Single source of truth for who approves marketplace listings: the Unit Head of
 * Student Enterprise Development (SAS unit code "ENT").
 */
class MarketplaceReviewers
{
    public const UNIT_CODE = 'ENT';

    public function __construct(private readonly UserRepository $users)
    {
    }

    public function isReviewer(?User $user): bool
    {
        return $user instanceof User && null !== $user->getId()
            && \in_array('ROLE_UNIT_HEAD', $user->getRoles(), true)
            && self::UNIT_CODE === $user->getStaffUnit()?->getCode();
    }

    /** @return list<User> */
    public function all(): array
    {
        return array_values(array_filter($this->users->findByRole('ROLE_UNIT_HEAD'), $this->isReviewer(...)));
    }
}
