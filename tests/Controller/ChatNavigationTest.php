<?php

namespace App\Tests\Controller;

use App\Entity\ChatThreadPreference;
use App\Entity\Notification;
use App\Entity\OfficeMessage;
use App\Entity\User;
use App\Service\ChatFileStorage;
use App\Service\ChatMessageSender;
use App\Service\ChatPhotoStorage;
use App\Service\MarketplaceConversationContext;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

class ChatNavigationTest extends WebTestCase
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
    public function testOwnThreadLinkReturnsEveryRegisteredRoleToInbox(string $role): void
    {
        $user = $this->person('self@example.test', 'Self', [$role]);
        $other = $this->person('other@example.test', 'Other');
        $this->message($other, $user, 'An existing conversation remains available.');
        $this->client->loginUser($user);
        $this->client->request('GET', '/messages/'.$user->getId().'?view=chat');

        self::assertResponseRedirects('/messages?view=chat', 303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.chat-welcome');
        self::assertSelectorNotExists('form.chat-compose-form');
        self::assertSelectorNotExists('a.office-chat-contact[href^="/messages/'.$user->getId().'"]');
        self::assertSelectorExists('a.office-chat-contact[href^="/messages/'.$other->getId().'"]');
        self::assertSame(1, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public static function inboxQueries(): iterable
    {
        yield 'archive' => ['archive', '', ['view' => 'archive']];
        yield 'search people' => ['people', 'Other Account', ['view' => 'people', 'q' => 'Other Account']];
        yield 'blank search' => ['chat', '   ', ['view' => 'chat']];
    }

    #[DataProvider('inboxQueries')]
    public function testOwnThreadRedirectKeepsInboxNavigationAndDropsProductContext(string $view, string $query, array $expected): void
    {
        $user = $this->person('self@example.test', 'Self');
        $this->person('other@example.test', 'Other');
        $this->client->loginUser($user);
        $this->client->request('GET', '/messages/'.$user->getId().'?'.http_build_query(['view' => $view, 'q' => $query, 'product' => 999999]));

        self::assertResponseStatusCodeSame(303);
        $location = $this->client->getResponse()->headers->get('Location');
        self::assertSame('/messages', parse_url($location, PHP_URL_PATH));
        parse_str(parse_url($location, PHP_URL_QUERY) ?? '', $parameters);
        self::assertSame($expected, $parameters);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.chat-rail-link.is-active[href="/messages?view='.$view.'"]');
        self::assertSelectorNotExists('form.chat-compose-form');
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSame($query === '   ' ? '' : $query, $this->client->getCrawler()->filter('#chat-account-search')->attr('value'));
    }

    public function testHeadRequestToOwnThreadAlsoReturnsToInbox(): void
    {
        $user = $this->person('self@example.test', 'Self');
        $this->client->loginUser($user);
        $this->client->request('HEAD', '/messages/'.$user->getId().'?view=people');

        self::assertResponseRedirects('/messages?view=people', 303);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    public function testLegacySelfMessagesAreHiddenWithoutDeletingHistoryOrAffectingOtherThreads(): void
    {
        $user = $this->person('self@example.test', 'Self');
        $other = $this->person('other@example.test', 'Other');
        $archived = $this->person('archived@example.test', 'Archived');
        $legacy = $this->message($user, $user, 'Legacy self message should not appear as a conversation.');
        $incoming = $this->message($other, $user, 'The real incoming conversation.');
        $this->message($archived, $user, 'The archived incoming conversation.');
        $preference = new ChatThreadPreference($user, $archived);
        $preference->setArchived(true);
        $this->manager->persist($preference);
        $this->manager->flush();
        $this->client->loginUser($user);

        foreach (['/messages', '/messages/search', '/messages?view=people', '/messages/search?view=people', '/messages?q=Self', '/messages/search?q=Self'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a.office-chat-contact[href^="/messages/'.$user->getId().'"]');
            self::assertStringNotContainsString('Legacy self message should not appear', $this->client->getResponse()->getContent());
        }
        $managedUser = $this->manager->find(User::class, $user->getId());
        $selfPreference = new ChatThreadPreference($managedUser, $managedUser);
        $selfPreference->setArchived(true);
        $this->manager->persist($selfPreference);
        $this->manager->flush();
        foreach (['/messages?view=archive', '/messages/search?view=archive'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('a.office-chat-contact[href^="/messages/'.$user->getId().'"]');
            self::assertSelectorExists('a.office-chat-contact[href^="/messages/'.$archived->getId().'"]');
        }
        $this->assertUnreadCount(2);
        $this->client->request('GET', '/messages/'.$other->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.office-chat-messages', 'The real incoming conversation.');
        self::assertSelectorExists('form.chat-compose-form[action="/messages/'.$other->getId().'"]');
        self::assertNotNull($this->manager->find(OfficeMessage::class, $incoming->getId())->getReadAt());
        $this->assertUnreadCount(1);
        self::assertSame(3, $this->manager->getRepository(OfficeMessage::class)->count([]));
        $storedLegacy = $this->manager->find(OfficeMessage::class, $legacy->getId());
        self::assertNotNull($storedLegacy);
        self::assertNull($storedLegacy->getReadAt());
        self::assertSame('Legacy self message should not appear as a conversation.', $storedLegacy->getBody());
    }

    public function testPostingToOwnThreadIsRejectedWithoutCreatingMessagesOrNotifications(): void
    {
        $user = $this->person('self@example.test', 'Self');
        $other = $this->person('other@example.test', 'Other');
        $this->client->loginUser($user);
        $this->client->request('GET', '/messages/'.$other->getId());
        self::assertResponseIsSuccessful();
        $form = $this->client->getCrawler()->selectButton('Send')->form(['office_message[body]' => 'A forged message to myself.']);
        $this->client->request('POST', '/messages/'.$user->getId().'?view=chat', $form->getPhpValues());

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public function testSenderServiceRejectsSelfMessageBeforeStoringAttachmentsOrWritingRecords(): void
    {
        $user = $this->person('self@example.test', 'Self');
        $message = new OfficeMessage($user, $user, $user->getFullName());
        $message->setBody('A direct attempt to message myself.');
        $message->setPhotoUpload(new UploadedFile(__FILE__, 'photo.png', 'image/png', null, true));
        $message->setAttachmentUpload(new UploadedFile(__FILE__, 'attachment.txt', 'text/plain', null, true));
        $photos = $this->createMock(ChatPhotoStorage::class);
        $photos->expects(self::never())->method('store');
        $files = $this->createMock(ChatFileStorage::class);
        $files->expects(self::never())->method('store');
        $files->expects(self::never())->method('originalName');
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $locks = $this->createMock(LockFactory::class);
        $locks->expects(self::never())->method('createLock');
        $sender = new ChatMessageSender($this->manager, $photos, $files, $urls, $locks, self::getContainer()->get(MarketplaceConversationContext::class));

        try {
            $sender->send($message);
            self::fail('Self messages must be rejected by the sender service.');
        } catch (\DomainException $error) {
            self::assertSame('Choose another user to message.', $error->getMessage());
        }
        self::assertNull($message->getId());
        self::assertNull($message->getPhotoFilename());
        self::assertNull($message->getAttachmentFilename());
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    private function person(string $email, string $firstName, array $roles = ['ROLE_USER']): User
    {
        $user = (new User())->setEmail($email)->setFirstName($firstName)->setLastName('Account')->setRoles($roles)->setPassword('unused');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function message(User $sender, User $recipient, string $body): OfficeMessage
    {
        $message = new OfficeMessage($this->manager->find(User::class, $sender->getId()), $this->manager->find(User::class, $recipient->getId()), $sender->getFullName());
        $message->setBody($body);
        $this->manager->persist($message);
        $this->manager->flush();

        return $message;
    }

    private function assertUnreadCount(int $expected): void
    {
        $this->client->request('GET', '/messages/count');
        self::assertResponseIsSuccessful();
        self::assertSame(['unreadCount' => $expected], json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
    }
}
