<?php

namespace App\Twig;

use App\Entity\User;
use App\Realtime\RealtimeAccess;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

class RealtimeExtension
{
    public function __construct(private readonly RealtimeAccess $access, private readonly RequestStack $requests)
    {
    }

    /** Connection details for the page's live-update controller; null outside a web request. */
    #[AsTwigFunction('realtime_config')]
    public function config(mixed $user): ?array
    {
        $request = $this->requests->getMainRequest();

        return null === $request ? null : $this->access->clientConfig($request, $user instanceof User ? $user : null);
    }
}
