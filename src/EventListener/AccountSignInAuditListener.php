<?php

namespace App\EventListener;

use App\Entity\AccountAuditLog;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AccountAudit;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Security monitoring for every account in DANGOP: sign-ins, failed sign-ins (including unknown emails and
 * lockouts after too many attempts), sign-outs and pages refused with "access denied".
 */
class AccountSignInAuditListener
{
    public function __construct(private readonly AccountAudit $audit, private readonly UserRepository $users, private readonly EntityManagerInterface $manager, private readonly Security $security)
    {
    }

    #[AsEventListener]
    public function onSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return;
        }
        $this->audit->record(AccountAuditLog::LOGIN, $user, 'Signed in.', [], $user);
        $this->manager->flush();
    }

    #[AsEventListener]
    public function onFailure(LoginFailureEvent $event): void
    {
        $identifier = $event->getPassport()?->getBadge(UserBadge::class)?->getUserIdentifier()
            ?? (string) $event->getRequest()->request->get('_username', '');
        $user = '' === trim($identifier) ? null : $this->users->findOneByEmailInsensitive($identifier);
        $lockout = $event->getException() instanceof TooManyLoginAttemptsAuthenticationException;
        if (!$user instanceof User) {
            // Nobody to attribute it to: keep the attempted email so repeated guessing is visible.
            $this->audit->write(AccountAuditLog::LOGIN_FAILED, null, $lockout ? 'Locked out: too many failed attempts.' : 'Sign-in attempt for an email with no account.', 'Unknown account <'.mb_substr(trim($identifier), 0, 150).'>');

            return;
        }
        $reason = match (true) {
            $lockout => 'Locked out: too many failed attempts.',
            !$user->isActive() => 'Blocked: account is '.strtolower($user->getAccountStatus()->label()).'.',
            default => 'Wrong password.',
        };
        // The person trying is not signed in, so the attempt is logged under the account it targeted.
        $this->audit->write(AccountAuditLog::LOGIN_FAILED, $user, $reason);
    }

    #[AsEventListener(priority: 64)]
    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof User && null !== $user->getId()) {
            $this->audit->write(AccountAuditLog::LOGOUT, $user, 'Signed out.');
        }
    }

    /** Pages a signed-in person was not allowed to open (attempts to reach another office's or the admin pages). */
    #[AsEventListener(priority: -90)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || Response::HTTP_FORBIDDEN !== $event->getResponse()->getStatusCode()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $request = $event->getRequest();
        $this->audit->write(AccountAuditLog::ACCESS_DENIED, $user, mb_substr(sprintf('Refused %s %s', $request->getMethod(), $request->getPathInfo()), 0, 255));
    }
}
