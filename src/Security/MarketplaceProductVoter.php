<?php

namespace App\Security;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Service\MarketplaceReviewers;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/** @extends Voter<string, MarketplaceProduct> */
class MarketplaceProductVoter extends Voter
{
    public const MANAGE = 'MARKETPLACE_MANAGE';
    /** Approved listings are public; unapproved ones only to their seller and the reviewer. */
    public const VIEW = 'MARKETPLACE_VIEW';
    /** Approve or reject: the SED Head, never on their own listing. */
    public const REVIEW = 'MARKETPLACE_REVIEW';

    public function __construct(private readonly MarketplaceReviewers $reviewers)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return \in_array($attribute, [self::MANAGE, self::VIEW, self::REVIEW], true) && $subject instanceof MarketplaceProduct;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return false;
        }
        $isSeller = $user->getId() === $subject->getSeller()->getId();

        return match ($attribute) {
            self::MANAGE => $isSeller,
            self::VIEW => $subject->isApproved() || $isSeller || $this->reviewers->isReviewer($user),
            self::REVIEW => !$isSeller && $this->reviewers->isReviewer($user),
        };
    }
}
