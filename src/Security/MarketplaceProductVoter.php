<?php

namespace App\Security;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/** @extends Voter<string, MarketplaceProduct> */
class MarketplaceProductVoter extends Voter
{
    public const MANAGE = 'MARKETPLACE_MANAGE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::MANAGE === $attribute && $subject instanceof MarketplaceProduct;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && null !== $user->getId() && $user->getId() === $subject->getSeller()->getId();
    }
}

