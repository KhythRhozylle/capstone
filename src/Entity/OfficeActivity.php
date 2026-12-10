<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * One activity in a workspace: the person, their role and office at the time, what they did, the affected record
 * and (for document changes) the values before and after. Entries are written once and never changed.
 */
#[ORM\Entity]
#[ORM\Index(columns: ['account_id', 'occurred_at'])]
#[ORM\Index(name: 'office_activity_unit', columns: ['unit_id', 'category', 'occurred_at'])]
class OfficeActivity
{
    public const CATEGORY_DOCUMENT = 'document';
    public const CATEGORY_ACCOUNT = 'account';
    public const CATEGORY_OFFICE = 'office';
    public const CATEGORY_LABELS = [self::CATEGORY_DOCUMENT => 'Documents', self::CATEGORY_ACCOUNT => 'Account', self::CATEGORY_OFFICE => 'Office services'];

    /** Read-only document pages that still count as handling the records: printing and exporting. */
    public const OUTPUT_ROUTES = ['office_documents_print', 'office_documents_pdf', 'office_document_print', 'office_document_pdf'];

    /** Page visits that are actions; any other visit only views a page and is not logged. */
    public const LOGGED_READ_ROUTES = ['app_logout', ...self::OUTPUT_ROUTES];

    /** Whether a request did something (added, changed, deleted, printed, signed out…) rather than only viewing. */
    public static function isAction(string $method, string $route): bool
    {
        return !\in_array(strtoupper($method), ['GET', 'HEAD'], true) || \in_array($route, self::LOGGED_READ_ROUTES, true);
    }

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column]
    private int $accountId;

    #[ORM\Column(length: 20)]
    private string $profileKey;

    #[ORM\Column(length: 180)]
    private string $actorName;

    #[ORM\Column(length: 12)]
    private string $method;

    #[ORM\Column(length: 2048)]
    private string $path;

    #[ORM\Column(length: 255)]
    private string $route;

    #[ORM\Column]
    private int $statusCode;

    #[ORM\Column]
    private \DateTimeImmutable $occurredAt;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $category = null;

    /** The office the activity belongs to: the document's office, otherwise the person's own office. */
    #[ORM\Column(nullable: true)]
    private ?int $unitId = null;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $officeName = null;

    #[ORM\Column(length: 20, nullable: true)]
    private ?string $directorate = null;

    #[ORM\Column(length: 120, nullable: true)]
    private ?string $actorRole = null;

    #[ORM\Column(length: 60, nullable: true)]
    private ?string $subjectType = null;

    #[ORM\Column(nullable: true)]
    private ?int $subjectId = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $summary = null;

    /** @var array<string, array{0: ?string, 1: ?string}>|null field => [before, after] */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $changes = null;

    /** Entries written before categories were stored get theirs from the page that was used. */
    public static function categoryOfRoute(string $route): string
    {
        return match (true) {
            1 === preg_match('/^(office_document|office_documents|office_status|staff_document|staff_documents)(_|$)/', $route) => self::CATEGORY_DOCUMENT,
            \in_array($route, ['app_login', 'app_logout', 'account_password', 'vpsas_profile_switch'], true), str_starts_with($route, 'vpsas_profile'), str_starts_with($route, 'staff_activity') => self::CATEGORY_ACCOUNT,
            default => self::CATEGORY_OFFICE,
        };
    }

    public function getCategory(): string
    {
        return $this->category ?? self::categoryOfRoute($this->route);
    }

    public function getCategoryLabel(): string
    {
        return self::CATEGORY_LABELS[$this->getCategory()] ?? 'Other';
    }

    public function getUnitId(): ?int
    {
        return $this->unitId;
    }

    public function getOfficeName(): ?string
    {
        return $this->officeName;
    }

    public function getDirectorate(): ?string
    {
        return $this->directorate;
    }

    public function getActorRole(): ?string
    {
        return $this->actorRole;
    }

    public function getSubjectType(): ?string
    {
        return $this->subjectType;
    }

    public function getSubjectId(): ?int
    {
        return $this->subjectId;
    }

    /** @return array<string, array{0: ?string, 1: ?string}> */
    public function getChanges(): array
    {
        return $this->changes ?? [];
    }

    public function getUserLabel(): string
    {
        return match ($this->profileKey) {
            'cesar' => 'Dr. Estrope',
            'mark' => 'Sir Mark',
            'dianne' => 'Ma’am Dianne',
            default => $this->actorName,
        };
    }

    public function getActionLabel(): string
    {
        if ($this->statusCode >= 400) {
            return 403 === $this->statusCode ? 'Denied' : 'Failed';
        }
        if ('app_login' === $this->route) {
            return 'Logged In';
        }
        if ('app_logout' === $this->route) {
            return 'Logged Out';
        }
        if ('vpsas_profile_switch' === $this->route) {
            return 'Switched';
        }
        if (\in_array($this->route, self::OUTPUT_ROUTES, true)) {
            return str_ends_with($this->route, '_pdf') ? 'Exported' : 'Printed';
        }
        if (in_array($this->method, ['GET', 'HEAD'], true)) {
            return 'Viewed';
        }
        if ('account_password' === $this->route) {
            return 'Password changed';
        }
        if ('office_document_delete' === $this->route) {
            return 'Archived';
        }
        if (str_ends_with($this->route, '_restore')) {
            return 'Restored';
        }
        if (null !== $this->changes && isset($this->changes['Status'])) {
            return 'Status changed';
        }
        if (str_contains($this->route, 'delete')) {
            return 'Deleted';
        }
        if ('vpsas_profile' === $this->route) {
            return 'Uploaded';
        }
        if ('vpsas_chat_thread' === $this->route) {
            return 'Sent';
        }

        return str_contains($this->route, 'new') ? 'Created' : 'Updated';
    }

    public function getDescription(): string
    {
        if ($this->statusCode >= 400) {
            return (403 === $this->statusCode ? 'Access was denied' : 'The action could not be completed').'.';
        }
        if ('app_login' === $this->route) {
            return 'Signed in to the system';
        }
        if ('app_logout' === $this->route) {
            return 'Signed out of the system';
        }
        if ('vpsas_profile_switch' === $this->route) {
            return 'Switched to '.$this->actorName.'’s profile';
        }
        if (null !== $this->summary && '' !== $this->summary) {
            return $this->summary;
        }
        if (\in_array($this->route, self::OUTPUT_ROUTES, true)) {
            return (str_ends_with($this->route, '_pdf') ? 'Exported ' : 'Printed ').(str_starts_with($this->route, 'office_documents_') ? 'the document register' : 'a document record');
        }
        if ('account_password' === $this->route && !\in_array($this->method, ['GET', 'HEAD'], true)) {
            return 'Changed the account password';
        }
        $resource = match (true) {
            str_contains($this->route, 'documentation') => 'documentation guide',
            str_contains($this->route, 'announcement') => 'announcement',
            str_contains($this->route, 'availability') => 'office availability',
            str_contains($this->route, 'appointment') => 'appointment',
            str_contains($this->route, 'office_hours') => 'office hours',
            str_contains($this->route, 'feedback') => 'student feedback',
            str_contains($this->route, 'document') => 'document request',
            str_contains($this->route, 'concern') => 'student concern',
            str_contains($this->route, 'chat') => 'chat conversation',
            str_contains($this->route, 'activity') => 'activity log',
            str_contains($this->route, 'profile') => 'profile',
            str_contains($this->route, 'dashboard') => 'dashboard',
            default => 'record',
        };
        if (in_array($this->method, ['GET', 'HEAD'], true)) {
            return 'Viewed '.$resource;
        }

        return match ($this->route) {
            'vpsas_profile' => 'Uploaded profile picture',
            'vpsas_chat_thread' => 'Sent a chat message',
            'vpsas_availability' => 'Marked the VPSAS office unavailable',
            'staff_availability' => 'Marked the office unavailable',
            'vpsas_availability_delete', 'staff_availability_delete' => 'Restored office availability',
            'staff_announcement_new' => 'Added a new announcement',
            default => match ($this->getActionLabel()) {
                'Deleted' => 'Deleted a '.$resource,
                'Created' => 'Added a new '.$resource,
                default => 'Updated '.$resource,
            },
        };
    }

    public function getActorName(): string
    {
        return $this->actorName;
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getRoute(): string
    {
        return $this->route;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
