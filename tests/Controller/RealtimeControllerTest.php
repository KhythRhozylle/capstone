<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Realtime\Topics;
use Symfony\Bridge\Doctrine\Security\User\EntityUserProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class RealtimeControllerTest extends WebTestCase
{
    public function testSignedOutVisitorsGetNoToken(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/realtime/token');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    public function testSignedInPersonGetsAFreshTokenForTheirOwnChannels(): void
    {
        $client = static::createClient();
        $user = (new User())->setEmail('realtime@example.test')->setFirstName('Real')->setLastName('Time')->setRoles(['ROLE_STUDENT']);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 31);
        $provider = $this->createStub(EntityUserProvider::class);
        $provider->method('refreshUser')->willReturn($user);
        $provider->method('supportsClass')->willReturn(true);
        static::getContainer()->set('security.user.provider.concrete.app_user_provider', $provider);
        $client->loginUser($user);

        $client->request('GET', 'http://192.168.1.20:8000/api/realtime/token');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame('http://192.168.1.20:3000/.well-known/mercure', $data['hubUrl']);
        self::assertSame(['exact' => [Topics::user(31), Topics::ANNOUNCEMENTS]], $data['topics']);
        self::assertNotEmpty($data['token']);
        self::assertGreaterThan(time(), $data['expiresAt']);
    }
}
