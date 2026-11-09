<?php

namespace App\Twig;

use App\Entity\User;
use App\Service\ChatInbox;
use Twig\Attribute\AsTwigFunction;

class ChatExtension
{
    public function __construct(private readonly ChatInbox $inbox)
    {
    }

    #[AsTwigFunction('chat_unread_count')]
    public function unreadCount(?User $user): int
    {
        return $user ? $this->inbox->unreadCount($user) : 0;
    }
}
