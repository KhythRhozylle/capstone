<?php

namespace App\EventListener;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/** Remembers when each account last signed in (shown in the VPSAS student directory). */
class LastLoginListener
{
    public function __construct(private readonly EntityManagerInterface $manager)
    {
    }

    #[AsEventListener]
    public function onLogin(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof User || null === $user->getId()) {
            return;
        }
        $user->recordLogin();
        $this->manager->flush();
    }
}
