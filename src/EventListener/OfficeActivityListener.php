<?php

namespace App\EventListener;

use App\Entity\OfficeActivity;
use App\Entity\User;
use App\Service\ActivityActor;
use App\Service\ActivityContext;
use App\Enum\OfficeProfile;
use App\Service\OfficeProfileContext;
use App\Service\StaffWorkspace;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

class OfficeActivityListener
{
    public function __construct(private readonly Security $security, private readonly OfficeProfileContext $profiles, private readonly EntityManagerInterface $manager, private readonly StaffWorkspace $workspace, private readonly ActivityActor $actors, private readonly ActivityContext $changes)
    {
    }

    #[AsEventListener(event: LoginSuccessEvent::class)]
    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User && $this->profiles->supports($user)) {
            $this->profiles->select($user, OfficeProfile::Cesar);
        }
    }

    #[AsEventListener(event: LogoutEvent::class, priority: 128)]
    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof User && $this->workspace->supports($user)) {
            $event->getRequest()->attributes->set('_office_activity_actor', $this->actor($user));
        }
    }

    #[AsEventListener(event: ResponseEvent::class, priority: -100)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route', '');
        if ('' === $route || str_starts_with($route, '_') || in_array($route, ['notifications_count', 'app_session_continue'], true) || $request->attributes->get('_browser_session_check')) {
            return;
        }
        // Only actions are logged (added, updated, deleted, printed, signed out…), not page views.
        if (!OfficeActivity::isAction($request->getMethod(), $route)) {
            return;
        }
        $actor = $request->attributes->get('_office_activity_actor');
        if (null === $actor) {
            $user = $this->security->getUser();
            if (!$user instanceof User || !$this->workspace->supports($user)) {
                return;
            }
            $actor = $this->actor($user);
        }
        [$accountId, $profileKey, $actorName, $context] = $actor;
        $status = $event->getResponse()->getStatusCode();
        // What was changed (document-level monitoring), only when the action succeeded.
        $subject = $status < 400 ? $this->changes->subject() : null;
        $category = null !== $subject ? OfficeActivity::CATEGORY_DOCUMENT : OfficeActivity::categoryOfRoute($route);
        $subjectType = $subject['type'] ?? null;
        $subjectId = $subject['id'] ?? null;
        if (null === $subject && \in_array($route, OfficeActivity::OUTPUT_ROUTES, true)) {
            $subjectType = str_starts_with($route, 'office_documents_') ? 'Register tab' : 'Document record';
            $subjectId = str_starts_with($route, 'office_documents_') ? ($request->query->getInt('sheet') ?: null) : ((int) $request->attributes->get('id') ?: null);
        }
        // Write only metadata; never flush pending ORM changes after a failed action.
        $this->manager->getConnection()->insert('office_activity', [
            'account_id' => $accountId, 'profile_key' => $profileKey, 'actor_name' => $actorName,
            'method' => $request->getMethod(), 'path' => substr($request->getPathInfo(), 0, 2048),
            'route' => $route, 'status_code' => $status,
            'occurred_at' => new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            'category' => $category,
            // A document belongs to its office; anything else to the person's own office.
            'unit_id' => $subject['unitId'] ?? $context['unitId'],
            'office_name' => null === ($name = $subject['office'] ?? $context['office']) ? null : mb_substr($name, 0, 180),
            'directorate' => $subject['directorate'] ?? $context['directorate'],
            'actor_role' => $context['role'],
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'summary' => null === $subject ? null : mb_substr($subject['summary'], 0, 255),
            'changes' => null === $subject || [] === $subject['changes'] ? null : json_encode($subject['changes'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ], ['occurred_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function actor(User $user): array
    {
        // Role and office as they are now, so the entry keeps them after a later reassignment.
        $context = $this->actors->describe($user);
        if ($this->profiles->supports($user)) {
            $profile = $this->profiles->current($user);

            return [$user->getId(), $profile->value, $profile->label(), $context];
        }

        return [$user->getId(), 'account', $user->getFullName(), $context];
    }

}
