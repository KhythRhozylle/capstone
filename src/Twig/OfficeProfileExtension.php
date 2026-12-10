<?php

namespace App\Twig;

use App\Entity\User;
use App\Enum\OfficeProfile;
use App\Service\OfficeProfileContext;
use Twig\Attribute\AsTwigFunction;

class OfficeProfileExtension
{
    public function __construct(private readonly OfficeProfileContext $profiles)
    {
    }

    #[AsTwigFunction('office_profile')]
    public function current(?User $user): ?array
    {
        if (!$this->profiles->supports($user)) {
            return null;
        }
        $profile = $this->profiles->current($user);

        return ['key' => $profile->value, 'name' => $profile->label(), 'title' => $profile->title(), 'initials' => $profile->initials(), 'photo' => $user->getProfilePhoto($profile->value), 'details' => self::details($user, $profile)];
    }

    /** First name of whoever is signed in: the active office profile on the shared VPSAS account, else the user's own. */
    #[AsTwigFunction('greeting_name')]
    public function greetingName(?User $user): string
    {
        if (null === $user) {
            return '';
        }
        if ($this->profiles->supports($user)) {
            return $this->profiles->current($user)->firstName();
        }
        $first = trim($user->getFirstName());

        return '' !== $first ? $first : $user->getFullName();
    }

    /** @return array{name: string, email: string, phone: string} */
    public static function details(User $user, OfficeProfile $profile): array
    {
        $saved = $user->getProfileDetails($profile->value);

        return ['name' => $saved['name'] ?? $profile->displayName(), 'email' => $saved['email'] ?? $user->getEmail(), 'phone' => $saved['phone'] ?? '1190'];
    }

    #[AsTwigFunction('office_profile_choices')]
    public function choices(): array
    {
        return array_map(static fn (OfficeProfile $profile) => ['key' => $profile->value, 'name' => $profile->label()], OfficeProfile::cases());
    }
}
