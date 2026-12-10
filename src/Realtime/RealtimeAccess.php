<?php

namespace App\Realtime;

use App\Entity\User;
use App\Service\StaffWorkspace;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

/**
 * Decides which live channels a person may listen to, and issues the short-lived token that
 * proves it to the hub. Browsers and mobile apps both use this.
 */
class RealtimeAccess
{
    public const TOKEN_LIFETIME = 3600;

    public function __construct(
        private readonly TokenFactoryInterface $defaultTokenFactory,
        private readonly StaffWorkspace $workspace,
        #[Autowire('%env(int:MERCURE_PORT)%')] private readonly int $hubPort,
    ) {
    }

    /**
     * @return array{exact: list<string>, urlpattern?: list<string>}
     */
    public function topicsFor(User $user): array
    {
        $exact = [Topics::user((int) $user->getId()), Topics::ANNOUNCEMENTS];
        if ($user->isStudent()) {
            return ['exact' => $exact];
        }

        $units = $this->workspace->visibleUnits($user);
        if (null === $units || array_intersect(['ROLE_VPSAS', 'ROLE_ADMIN'], $user->getRoles())) {
            return ['exact' => $exact, 'urlpattern' => [Topics::ALL_UNITS]];
        }
        $own = $this->workspace->supports($user) ? $this->workspace->personalUnit($user) : null;
        foreach (null !== $own ? [...$units, $own] : $units as $unit) {
            $exact[] = Topics::unit((int) $unit->getId());
        }

        return ['exact' => array_values(array_unique($exact))];
    }

    public function subscriberToken(User $user): string
    {
        return $this->defaultTokenFactory->create(
            [new Grant([Grant::ACTION_SUBSCRIBE], $this->topicsFor($user))],
            ['sub' => 'user-'.$user->getId(), 'exp' => new \DateTimeImmutable('+'.self::TOKEN_LIFETIME.' seconds')],
        );
    }

    /** The hub address as seen by this visitor: same host or IP they opened the site with. */
    public function hubUrl(Request $request): string
    {
        $host = $request->getHost();
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '['.$host.']'; // IPv6 literal
        }

        return \sprintf('%s://%s:%d/.well-known/mercure', $request->getScheme(), $host, $this->hubPort);
    }

    /**
     * Everything a client needs to connect. Anonymous visitors only get public announcements.
     *
     * "topics" maps a Mercure matcher type to its patterns: subscribe with one "match=" query
     * parameter per "exact" topic and one "match_urlpattern=" per "urlpattern" pattern.
     *
     * @return array{hubUrl: string, token: ?string, topics: array{exact: list<string>, urlpattern?: list<string>}, expiresAt: ?int}
     */
    public function clientConfig(Request $request, ?User $user): array
    {
        if (null === $user) {
            return ['hubUrl' => $this->hubUrl($request), 'token' => null, 'topics' => ['exact' => [Topics::ANNOUNCEMENTS]], 'expiresAt' => null];
        }

        return [
            'hubUrl' => $this->hubUrl($request),
            'token' => $this->subscriberToken($user),
            'topics' => $this->topicsFor($user),
            'expiresAt' => time() + self::TOKEN_LIFETIME,
        ];
    }
}
