<?php

namespace App\Tests\Service;

use App\Entity\SasDirectorate;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Realtime\RealtimeAccess;
use App\Realtime\Topics;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;

class RealtimeAccessTest extends KernelTestCase
{
    public function testStudentGetsOnlyTheirOwnAndPublicChannels(): void
    {
        $topics = $this->access()->topicsFor(self::user(7, ['ROLE_STUDENT']));

        self::assertSame(['exact' => [Topics::user(7), Topics::ANNOUNCEMENTS]], $topics);
    }

    public function testUnitStaffGetTheirUnitChannelOnly(): void
    {
        $topics = $this->access()->topicsFor(self::user(8, ['ROLE_STAFF'], self::unit(3)));

        self::assertSame([Topics::user(8), Topics::ANNOUNCEMENTS, Topics::unit(3)], $topics['exact']);
        self::assertArrayNotHasKey('urlpattern', $topics);
    }

    public function testVpsasAndAdminsHearEveryUnit(): void
    {
        foreach (['ROLE_VPSAS', 'ROLE_ADMIN'] as $role) {
            $topics = $this->access()->topicsFor(self::user(9, [$role]));
            self::assertSame([Topics::ALL_UNITS], $topics['urlpattern'], $role);
        }
    }

    public function testHubAddressFollowsTheHostTheVisitorUsed(): void
    {
        $access = $this->access();

        self::assertSame('http://192.168.1.20:3000/.well-known/mercure', $access->hubUrl(Request::create('http://192.168.1.20:8000/staff')));
        self::assertSame('http://capstone.test:3000/.well-known/mercure', $access->hubUrl(Request::create('http://capstone.test/')));
        self::assertSame('http://[::1]:3000/.well-known/mercure', $access->hubUrl(Request::create('http://[::1]:8000/')));
    }

    public function testTokenGrantsExactlyThePersonsChannelsForOneHour(): void
    {
        $user = self::user(7, ['ROLE_STUDENT']);
        $claims = self::claims($this->access()->subscriberToken($user));

        self::assertSame('user-7', $claims['sub']);
        self::assertSame(['subscribe'], $claims['authorization_details'][0]['actions']);
        self::assertSame(
            [['match' => Topics::user(7)], ['match' => Topics::ANNOUNCEMENTS]],
            $claims['authorization_details'][0]['topics'],
        );
        self::assertEqualsWithDelta(time() + RealtimeAccess::TOKEN_LIFETIME, $claims['exp'], 5);
    }

    public function testAnonymousVisitorsGetPublicAnnouncementsWithoutAToken(): void
    {
        $config = $this->access()->clientConfig(Request::create('http://10.0.0.5:8000/'), null);

        self::assertNull($config['token']);
        self::assertSame(['exact' => [Topics::ANNOUNCEMENTS]], $config['topics']);
        self::assertSame('http://10.0.0.5:3000/.well-known/mercure', $config['hubUrl']);
    }

    private function access(): RealtimeAccess
    {
        return static::getContainer()->get(RealtimeAccess::class);
    }

    /** @param list<string> $roles */
    private static function user(int $id, array $roles, ?SasUnit $unit = null): User
    {
        $user = (new User())->setEmail("person{$id}@example.test")->setFirstName('Test')->setLastName('Person')->setRoles($roles);
        if (null !== $unit) {
            $user->setStaffUnit($unit);
        }
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private static function unit(int $id): SasUnit
    {
        $unit = new SasUnit('UNIT'.$id, 'Unit '.$id, new SasDirectorate('SDS', 'Student Development Services'));
        (new \ReflectionProperty(SasUnit::class, 'id'))->setValue($unit, $id);

        return $unit;
    }

    /** @return array<string, mixed> */
    private static function claims(string $jwt): array
    {
        return json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), true, flags: \JSON_THROW_ON_ERROR);
    }
}
