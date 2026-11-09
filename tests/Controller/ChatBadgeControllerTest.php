<?php

namespace App\Tests\Controller;

use App\Entity\ChatThreadPreference;
use App\Entity\OfficeMessage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class ChatBadgeControllerTest extends WebTestCase
{
    private array $databaseEnvironment;
    private KernelBrowser $client;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseEnvironment = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->manager->getConnection()->executeStatement('PRAGMA foreign_keys = ON');
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        [$env, $server] = $this->databaseEnvironment;
        if (null === $env) {
            unset($_ENV['DATABASE_URL']);
        } else {
            $_ENV['DATABASE_URL'] = $env;
        }
        if (null === $server) {
            unset($_SERVER['DATABASE_URL']);
        } else {
            $_SERVER['DATABASE_URL'] = $server;
        }
    }

    public static function roles(): iterable
    {
        foreach (['ROLE_USER', 'ROLE_STUDENT', 'ROLE_STAFF', 'ROLE_GUIDANCE', 'ROLE_DIRECTOR', 'ROLE_VPSAS_SECRETARIAT', 'ROLE_VPSAS', 'ROLE_ADMIN'] as $role) {
            yield $role => [$role];
        }
    }

    #[DataProvider('roles')]
    public function testSharedTopbarShowsUnreadBadgeForEveryRegisteredRole(string $role): void
    {
        $recipient = $this->person('recipient@example.test', [$role]);
        $sender = $this->person('sender@example.test');
        $this->message($sender, $recipient);
        $this->client->loginUser($recipient);
        $this->client->request('GET', '/marketplace');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a.topbar-icon.chat-link[href="/messages"][aria-label="Chat"]');
        $this->assertBadgeCount(1);
        $this->assertEndpointCount(1);
    }

    public function testCounterRequiresLoginAndCannotExposeAnotherUsersUnreadMessages(): void
    {
        $this->client->request('GET', '/messages/count');
        self::assertResponseRedirects('/login');

        $recipient = $this->person('recipient@example.test');
        $other = $this->person('other@example.test');
        $sender = $this->person('sender@example.test');
        $this->message($sender, $recipient);
        $this->message($sender, $recipient);
        $this->message($recipient, $other);
        for ($index = 0; $index < 3; ++$index) {
            $this->message($sender, $other);
        }
        $this->client->loginUser($recipient);
        $this->client->request('GET', '/messages/count?user='.$other->getId().'&recipient='.$other->getId());
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"unreadCount":2}', $this->client->getResponse()->getContent());
        self::assertStringContainsString('private', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $this->client->loginUser($other);
        $this->assertEndpointCount(4);
        $this->client->loginUser($sender);
        $this->assertEndpointCount(0);
    }

    public function testBadgeDisplaysTheExactNumberOfUnreadMessagesAboveNinetyNine(): void
    {
        $recipient = $this->person('recipient@example.test');
        $sender = $this->person('sender@example.test');
        for ($index = 0; $index < 101; ++$index) {
            $this->message($sender, $recipient);
        }
        $this->message($sender, $recipient, true);
        $this->client->loginUser($recipient);
        $this->client->request('GET', '/marketplace');

        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(101);
        $this->assertEndpointCount(101);
    }

    public function testNewMessagesShowTheBadgeAndOpeningAThreadClearsOnlyItsUnreadMessages(): void
    {
        $recipient = $this->person('recipient@example.test');
        $sender = $this->person('sender@example.test');
        $other = $this->person('other@example.test');
        $this->client->loginUser($recipient);
        $this->client->request('GET', '/marketplace');
        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(0);

        $first = $this->message($sender, $recipient);
        $second = $this->message($sender, $recipient);
        $this->client->request('GET', '/marketplace');
        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(2);
        $this->assertEndpointCount(2);

        $unrelated = $this->message($other, $recipient);
        $this->client->request('GET', '/messages/'.$sender->getId());
        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(1);
        self::assertNotNull($this->manager->find(OfficeMessage::class, $first->getId())->getReadAt());
        self::assertNotNull($this->manager->find(OfficeMessage::class, $second->getId())->getReadAt());
        self::assertNull($this->manager->find(OfficeMessage::class, $unrelated->getId())->getReadAt());
        $this->assertEndpointCount(1);

        $this->client->request('GET', '/messages/'.$other->getId());
        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(0);
        $this->assertEndpointCount(0);
    }

    public function testRepliedToLegacyMessagesAreExcludedAndArchivedUnreadMessagesStillCount(): void
    {
        $recipient = $this->person('recipient@example.test');
        $sender = $this->person('sender@example.test');
        $archived = $this->person('archived@example.test');
        $legacy = $this->message($sender, $recipient);
        $this->message($recipient, $sender);
        $this->message($sender, $recipient);
        $this->message($archived, $recipient);
        $this->message($archived, $recipient);
        $preference = new ChatThreadPreference($recipient, $archived);
        $preference->setArchived(true);
        $this->manager->persist($preference);
        $this->manager->flush();
        $this->client->loginUser($recipient);
        $this->client->request('GET', '/messages');

        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(3);
        self::assertSelectorTextSame('a.office-chat-contact[href^="/messages/'.$sender->getId().'"] .chat-received-count', '1');
        self::assertSelectorNotExists('a.office-chat-contact[href^="/messages/'.$archived->getId().'"]');
        self::assertNull($this->manager->find(OfficeMessage::class, $legacy->getId())->getReadAt());
        $this->assertEndpointCount(3);
        $this->client->request('GET', '/messages?view=archive');
        self::assertResponseIsSuccessful();
        $this->assertBadgeCount(3);
        self::assertSelectorTextSame('a.office-chat-contact[href^="/messages/'.$archived->getId().'"] .chat-received-count', '2');
    }

    private function person(string $email, array $roles = ['ROLE_USER']): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Badge')->setLastName('Account')
            ->setRoles($roles)->setPassword('unused');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function message(User $sender, User $recipient, bool $read = false): OfficeMessage
    {
        $message = new OfficeMessage(
            $this->manager->find(User::class, $sender->getId()),
            $this->manager->find(User::class, $recipient->getId()),
            $sender->getFullName(),
        );
        $message->setBody('An actual persisted message for the unread badge.');
        if ($read) {
            $message->markRead();
        }
        $this->manager->persist($message);
        $this->manager->flush();

        return $message;
    }

    private function assertBadgeCount(int $expected): void
    {
        $selector = 'a.topbar-icon.chat-link .chat-count';
        self::assertSelectorExists($selector);
        if (0 === $expected) {
            self::assertSelectorExists($selector.'[hidden]');
        } else {
            self::assertSelectorTextSame($selector, (string) $expected);
            self::assertSelectorNotExists($selector.'[hidden]');
        }
    }

    private function assertEndpointCount(int $expected): void
    {
        $this->client->request('GET', '/messages/count');
        self::assertResponseIsSuccessful();
        self::assertSame(['unreadCount' => $expected], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }
}
