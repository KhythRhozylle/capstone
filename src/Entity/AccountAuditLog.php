<?php

namespace App\Entity;

use App\Repository\AccountAuditLogRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One system-level event: account management (who did what to which account, with the values before and after)
 * or security (sign-ins, failed sign-ins and lockouts, sign-outs, denied access, ended sessions). Each entry keeps
 * the role and office the person had at the time.
 * Entries are append-only: there are no setters, and names are stored as text so the history stays readable
 * even after an account is renamed or removed.
 */
#[ORM\Entity(repositoryClass: AccountAuditLogRepository::class, readOnly: true)]
#[ORM\Index(name: 'account_audit_target', fields: ['targetId', 'occurredAt'])]
#[ORM\Index(name: 'account_audit_time', fields: ['occurredAt'])]
class AccountAuditLog
{
    public const CREATED = 'account.created';
    public const UPDATED = 'account.updated';
    public const STATUS_CHANGED = 'account.status_changed';
    public const PASSWORD_RESET = 'account.password_reset';
    public const PASSWORD_CHANGED = 'account.password_changed';
    public const DELETED = 'account.deleted';
    public const LOGIN = 'account.login';
    public const LOGIN_FAILED = 'account.login_failed';
    public const LOGOUT = 'account.logout';
    public const ACCESS_DENIED = 'security.access_denied';
    public const SESSION_REVOKED = 'security.session_revoked';

    /** Sign-in and access events; everything else is account management. */
    public const SECURITY_ACTIONS = [self::LOGIN, self::LOGIN_FAILED, self::LOGOUT, self::ACCESS_DENIED, self::SESSION_REVOKED];

    public const LABELS = [
        self::CREATED => 'Account created',
        self::UPDATED => 'Account updated',
        self::STATUS_CHANGED => 'Status changed',
        self::PASSWORD_RESET => 'Password reset',
        self::PASSWORD_CHANGED => 'Password changed',
        self::DELETED => 'Account deleted',
        self::LOGIN => 'Signed in',
        self::LOGIN_FAILED => 'Failed sign-in',
        self::LOGOUT => 'Signed out',
        self::ACCESS_DENIED => 'Access denied',
        self::SESSION_REVOKED => 'Session ended',
    ];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(nullable: true)]
    private ?int $actorId;

    #[ORM\Column(length: 180)]
    private string $actorName;

    #[ORM\Column(length: 40)]
    private string $action;

    #[ORM\Column(nullable: true)]
    private ?int $targetId;

    #[ORM\Column(length: 180)]
    private string $targetLabel;

    #[ORM\Column(length: 255)]
    private string $summary;

    /** @var array<string, array{0: mixed, 1: mixed}> field => [before, after] */
    #[ORM\Column(type: Types::JSON)]
    private array $changes;

    #[ORM\Column(length: 45, nullable: true)]
    private ?string $ipAddress;

    /** The person's role and office when it happened. */
    #[ORM\Column(length: 120, nullable: true)]
    private ?string $actorRole;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $actorOffice;

    /** @param array<string, array{0: mixed, 1: mixed}> $changes */
    public function __construct(string $action, ?int $actorId, string $actorName, ?int $targetId, string $targetLabel, string $summary, array $changes = [], ?string $ipAddress = null, ?\DateTimeImmutable $occurredAt = null, ?string $actorRole = null, ?string $actorOffice = null)
    {
        $this->action = $action;
        $this->actorId = $actorId;
        $this->actorName = mb_substr($actorName, 0, 180);
        $this->targetId = $targetId;
        $this->targetLabel = mb_substr($targetLabel, 0, 180);
        $this->summary = mb_substr($summary, 0, 255);
        $this->changes = $changes;
        $this->ipAddress = $ipAddress;
        $this->actorRole = null === $actorRole ? null : mb_substr($actorRole, 0, 120);
        $this->actorOffice = null === $actorOffice ? null : mb_substr($actorOffice, 0, 180);
        $this->occurredAt = $occurredAt ?? new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getActorId(): ?int
    {
        return $this->actorId;
    }

    public function getActorName(): string
    {
        return $this->actorName;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getActionLabel(): string
    {
        return self::LABELS[$this->action] ?? $this->action;
    }

    public function getTargetId(): ?int
    {
        return $this->targetId;
    }

    public function getTargetLabel(): string
    {
        return $this->targetLabel;
    }

    public function getSummary(): string
    {
        return $this->summary;
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public function getChanges(): array
    {
        return $this->changes;
    }

    public function getIpAddress(): ?string
    {
        return $this->ipAddress;
    }

    public function getActorRole(): ?string
    {
        return $this->actorRole;
    }

    public function getActorOffice(): ?string
    {
        return $this->actorOffice;
    }

    public function getCategory(): string
    {
        return \in_array($this->action, self::SECURITY_ACTIONS, true) ? 'Security' : 'User management';
    }
}
