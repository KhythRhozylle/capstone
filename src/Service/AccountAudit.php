<?php

namespace App\Service;

use App\Entity\AccountAuditLog;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/** Writes system-level events (account management and security) to the append-only audit log. */
class AccountAudit
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly Security $security,
        private readonly RequestStack $requests,
        private readonly OfficeProfileContext $profiles,
        private readonly ActivityActor $actors,
    ) {
    }

    /**
     * Queues an entry; it is saved with the change it describes (the caller flushes, usually in a transaction).
     *
     * @param array<string, array{0: mixed, 1: mixed}> $changes
     */
    public function record(string $action, ?User $target, string $summary, array $changes = [], ?User $actor = null, ?string $targetLabel = null): AccountAuditLog
    {
        $actor ??= $this->security->getUser() instanceof User ? $this->security->getUser() : null;
        $context = null === $actor ? null : $this->actors->describe($actor);
        $entry = new AccountAuditLog(
            $action,
            $actor?->getId(),
            // On the shared VPSAS account this is the active profile (Cesar, Dianne or Mark), so actions stay attributable.
            null === $actor ? 'System' : $this->profiles->actorName($actor),
            $target?->getId(),
            $targetLabel ?? (null === $target ? '' : self::label($target)),
            $summary,
            $changes,
            $this->requests->getMainRequest()?->getClientIp(),
            null,
            $context['role'] ?? null,
            $context['office'] ?? null,
        );
        $this->manager->persist($entry);

        return $entry;
    }

    /**
     * Saves a security event at once, without flushing anything else: used while a request is being refused or a
     * session is ending, when other pending changes must never be saved by accident.
     */
    public function write(string $action, ?User $subject, string $summary, ?string $targetLabel = null): void
    {
        $context = null === $subject ? null : $this->actors->describe($subject);
        $this->manager->getConnection()->insert('account_audit_log', [
            'occurred_at' => new \DateTimeImmutable(),
            'actor_id' => $subject?->getId(),
            'actor_name' => mb_substr(null === $subject ? 'Unknown' : ($this->profiles->actorName($subject) ?: $subject->getEmail()), 0, 180),
            'action' => $action,
            'target_id' => $subject?->getId(),
            'target_label' => mb_substr($targetLabel ?? (null === $subject ? '' : self::label($subject)), 0, 180),
            'summary' => mb_substr($summary, 0, 255),
            'changes' => '[]',
            'ip_address' => $this->requests->getMainRequest()?->getClientIp(),
            'actor_role' => $context['role'] ?? null,
            'actor_office' => null === ($context['office'] ?? null) ? null : mb_substr($context['office'], 0, 180),
        ], ['occurred_at' => Types::DATETIME_IMMUTABLE]);
    }

    public static function label(User $user): string
    {
        $name = trim($user->getFullName());

        return '' === $name ? $user->getEmail() : $name.' <'.$user->getEmail().'>';
    }
}
