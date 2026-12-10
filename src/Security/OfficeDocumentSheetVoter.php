<?php

namespace App\Security;

use App\Entity\OfficeDocumentSheet;
use App\Entity\User;
use App\Service\OfficeDocumentSheets;
use App\Service\StaffScope;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * VIEW: the official may open the tab and edit the records already on it (same reach as the records themselves).
 * MANAGE: the tab belongs to the official's own office, so they may add records and columns to it, rename it or delete it.
 *
 * @extends Voter<string, OfficeDocumentSheet>
 */
class OfficeDocumentSheetVoter extends Voter
{
    public const VIEW = 'OFFICE_DOCUMENT_SHEET_VIEW';
    public const MANAGE = 'OFFICE_DOCUMENT_SHEET_MANAGE';

    public function __construct(private readonly OfficeDocumentSheets $sheets)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::VIEW, self::MANAGE], true) && $subject instanceof OfficeDocumentSheet;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        // Routes using this voter already require ROLE_STAFF.
        if (!$user instanceof User) {
            return false;
        }
        $unit = $subject->getUnit();
        if ($this->sheets->ownUnit($user)?->getId() === $unit->getId()) {
            return true;
        }
        if (self::MANAGE === $attribute) {
            return false;
        }
        $scope = StaffScope::for($user);
        if ($scope->unrestricted) {
            return true;
        }
        if ($scope->directorateCode) {
            return $unit->getDirectorate()->getCode() === $scope->directorateCode && 'VPSAS' !== $unit->getCode();
        }

        return null !== $scope->unit && $scope->unit->getId() === $unit->getId();
    }
}
