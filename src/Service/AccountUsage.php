<?php

namespace App\Service;

use App\Entity\AccountAuditLog;
use App\Entity\OfficeActivity;
use App\Entity\StudentProfile;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;

/**
 * Whether an account has history (signed in, or is referenced by any record). Only unused accounts may be
 * deleted; everything else is deactivated so documents, messages and audit trails keep their author.
 */
class AccountUsage
{
    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    public function isUsed(User $user): bool
    {
        if (null !== $user->getLastLoginAt()) {
            return true;
        }
        if (null === $user->getId()) {
            return false;
        }
        // Every relation that points at a user is checked, so tables added later are covered automatically.
        foreach ($this->manager->getMetadataFactory()->getAllMetadata() as $metadata) {
            // The audit trail never counts, and a student profile is removed together with its account.
            if (\in_array($metadata->getName(), [AccountAuditLog::class, StudentProfile::class], true)) {
                continue;
            }
            foreach ($metadata->getAssociationMappings() as $field => $mapping) {
                if (User::class !== $mapping['targetEntity'] || !($mapping['type'] & ClassMetadata::TO_ONE) || !$mapping->isOwningSide()) {
                    continue;
                }
                if ($this->count($metadata->getName(), $field, $user) > 0) {
                    return true;
                }
            }
        }

        return $this->manager->getRepository(OfficeActivity::class)->count(['accountId' => $user->getId()]) > 0;
    }

    private function count(string $class, string $field, User $user): int
    {
        return (int) $this->manager->createQueryBuilder()->select('COUNT(e)')->from($class, 'e')
            ->andWhere('e.'.$field.' = :user')->setParameter('user', $user)
            ->getQuery()->getSingleScalarResult();
    }
}
