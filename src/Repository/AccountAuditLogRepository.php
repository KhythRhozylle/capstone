<?php

namespace App\Repository;

use App\Entity\AccountAuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<AccountAuditLog> */
class AccountAuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AccountAuditLog::class);
    }

    /** @return list<AccountAuditLog> newest first */
    public function forTarget(int $targetId, int $limit = 50): array
    {
        return $this->findBy(['targetId' => $targetId], ['occurredAt' => 'DESC', 'id' => 'DESC'], $limit);
    }

    /** @return list<AccountAuditLog> newest first */
    public function latest(int $limit = 30): array
    {
        return $this->findBy([], ['occurredAt' => 'DESC', 'id' => 'DESC'], $limit);
    }
}
