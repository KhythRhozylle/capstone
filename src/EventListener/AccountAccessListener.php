<?php

namespace App\EventListener;

use App\Entity\AccountAuditLog;
use App\Entity\User;
use App\Service\AccountAudit;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Runs on every request of a signed-in user, after the firewall has loaded the account fresh from the database:
 * - a deactivated or suspended account is signed out at once, so open sessions end without waiting for expiry;
 * - an account still on a temporary password is sent to the password page until it sets its own.
 */
class AccountAccessListener
{
    /** Routes a user on a temporary password may still open. */
    private const ALLOWED_ROUTES = ['account_password', 'app_logout', 'app_login', 'app_session_continue'];

    public function __construct(private readonly Security $security, private readonly UrlGeneratorInterface $urls, private readonly AccountAudit $audit)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $request = $event->getRequest();
        if (!$user->isActive()) {
            $message = $user->getAccountStatus()->signInMessage();
            $this->audit->write(AccountAuditLog::SESSION_REVOKED, $user, 'Open session ended: the account is '.strtolower($user->getAccountStatus()->label()).'.');
            $this->security->logout(false);
            $session = $request->hasSession() ? $request->getSession() : null;
            if ($session instanceof FlashBagAwareSessionInterface) {
                $session->getFlashBag()->add('error', $message);
            }
            $event->setResponse(new RedirectResponse($this->urls->generate('app_login')));

            return;
        }
        $route = (string) $request->attributes->get('_route');
        if (!$user->mustChangePassword() || \in_array($route, self::ALLOWED_ROUTES, true) || str_starts_with($route, '_')) {
            return;
        }
        // Only page navigations are sent to the password page. Background calls (the tab-session check, counters)
        // get a plain refusal: a redirect there would be read as an ended session and sign the person out.
        if ($request->isMethod('GET') && !$request->isXmlHttpRequest() && 'json' !== $request->getRequestFormat(null)) {
            $event->setResponse(new RedirectResponse($this->urls->generate('account_password')));

            return;
        }
        $event->setResponse(new JsonResponse(['error' => 'Set your own password first.', 'redirect' => $this->urls->generate('account_password')], Response::HTTP_FORBIDDEN));
    }
}
