<?php

namespace App\Security;

use App\Entity\User;
use App\Service\MarketplaceReviewers;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * Grants access to the Product Approval section of the staff workspace.
 *
 * @extends Voter<string, null>
 */
class MarketplaceReviewerVoter extends Voter
{
    public const REVIEWER = 'MARKETPLACE_REVIEWER';

    public function __construct(private readonly MarketplaceReviewers $reviewers)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::REVIEWER === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();

        return $user instanceof User && $this->reviewers->isReviewer($user);
    }
}
