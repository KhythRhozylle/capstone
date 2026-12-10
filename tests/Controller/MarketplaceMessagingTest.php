<?php

namespace App\Tests\Controller;

use App\Entity\MarketplaceProduct;
use App\Entity\Notification;
use App\Entity\OfficeMessage;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use App\Service\ChatMessageSender;
use App\Tests\Support\MarketplaceApprovalHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class MarketplaceMessagingTest extends WebTestCase
{
    use MarketplaceApprovalHelpers;

    private array $databaseEnvironment;
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private User $buyer;
    private User $seller;
    private User $other;
    private MarketplaceProduct $product;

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
        $this->buyer = $this->person('buyer@example.test', 'Buyer');
        $this->seller = $this->person('seller@example.test', 'Seller');
        $this->other = $this->person('other@example.test', 'Other');
        $this->product = $this->listing($this->seller, 'Campus backpack');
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

    public function testContactRequiresLoginCsrfAndAnotherSellerWithoutSendingAutomatically(): void
    {
        $url = '/marketplace/'.$this->product->getId().'/contact';
        $this->client->request('POST', $url);
        self::assertResponseRedirects('/login');
        $this->client->loginUser($this->buyer);
        $this->client->request('POST', $url, ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/marketplace/'.$this->product->getId());
        $form = $this->client->getCrawler()->filter('form.marketplace-contact-form button[type="submit"]')->form();
        $token = $form->getPhpValues()['_token'];
        $this->client->submit($form);
        self::assertResponseRedirects($this->thread($this->seller), 303);
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.chat-product-context', 'Campus backpack');
        self::assertSelectorExists('form.chat-compose-form[action="'.$this->thread($this->seller).'"]');
        self::assertSelectorNotExists('.chat-message-product');
        self::assertSelectorNotExists('body.staff');
        $this->client->loginUser($this->seller);
        $this->client->request('POST', $url, ['_token' => $token]);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('You cannot contact yourself', $this->client->getResponse()->getContent());
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
    }

    public function testProductInquiryAppearsOnlyOnInitialSentMessageAndNotFollowupsOrSellerReply(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->seller));
        $this->client->submitForm('Send', ['office_message[body]' => 'Is the backpack still available?']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $message = $this->manager->getRepository(OfficeMessage::class)->findOneBy([]);
        self::assertSame($this->buyer->getId(), $message->getSender()->getId());
        self::assertSame($this->seller->getId(), $message->getRecipient()->getId());
        self::assertSame($this->buyer->getFullName(), $message->getSenderName());
        self::assertSame($this->product->getId(), $message->getMarketplaceProduct()->getId());
        self::assertSame('Campus backpack', $message->getProductName());
        $notification = $this->manager->getRepository(Notification::class)->findOneBy(['recipient' => $this->seller]);
        self::assertSame($this->generalThread($this->buyer), $notification->getLink());
        self::assertStringContainsString('Campus backpack', $notification->getBody());
        $this->client->followRedirect();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorExists('form.chat-compose-form[action="'.$this->generalThread($this->seller).'"]');
        self::assertSelectorCount(1, '.chat-message-product');
        $this->client->submitForm('Send', ['office_message[body]' => 'I can collect it tomorrow.']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $followup = $this->manager->getRepository(OfficeMessage::class)->findOneBy([], ['id' => 'DESC']);
        self::assertNull($followup->getMarketplaceProduct());
        self::assertNull($followup->getProductName());
        $this->client->loginUser($this->seller);
        $this->client->request('GET', '/messages');
        $contact = $this->client->getCrawler()->filter('a.office-chat-contact[href^="'.$this->generalThread($this->buyer).'"]');
        self::assertCount(1, $contact);
        self::assertSame($this->generalThread($this->buyer), parse_url($contact->attr('href'), PHP_URL_PATH));
        self::assertStringNotContainsString('product=', $contact->attr('href'));
        $this->client->click($contact->link());
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(1, '.chat-message-product');
        self::assertSelectorTextContains('.office-chat-messages', 'Is the backpack still available?');
        self::assertSelectorExists('.chat-message-product a[href="/marketplace/'.$this->product->getId().'"]');
        self::assertSelectorNotExists('.chat-message-product a[href*="product="]');
        self::assertSelectorExists('form.chat-compose-form[action="'.$this->generalThread($this->buyer).'"]');
        $this->client->submitForm('Send', ['office_message[body]' => 'Yes, it is available.']);
        self::assertResponseRedirects($this->generalThread($this->buyer), 303);
        $reply = $this->manager->getRepository(OfficeMessage::class)->findOneBy([], ['id' => 'DESC']);
        self::assertSame($this->seller->getId(), $reply->getSender()->getId());
        self::assertSame($this->buyer->getId(), $reply->getRecipient()->getId());
        self::assertNull($reply->getMarketplaceProduct());
        self::assertNull($reply->getProductName());
        self::assertSame(3, $this->manager->getRepository(OfficeMessage::class)->count([]));
        $notification = $this->manager->getRepository(Notification::class)->findOneBy(['recipient' => $this->buyer]);
        self::assertSame($this->generalThread($this->seller), $notification->getLink());
        $this->client->followRedirect();
        self::assertSelectorCount(1, '.chat-message-product');
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->generalThread($this->seller));
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(1, '.chat-message-product');
        self::assertSelectorTextContains('.office-chat-messages', 'Yes, it is available.');
        $this->client->loginUser($this->other);
        $this->client->request('GET', $this->generalThread($this->seller));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-message-product');
        self::assertSelectorTextNotContains('.office-chat-messages', 'Is the backpack still available?');
        self::assertSelectorTextNotContains('.office-chat-messages', 'Yes, it is available.');
    }

    public function testInvalidInitialMessageKeepsPendingProductUntilSuccessfulSend(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->seller));
        $this->client->submitForm('Send', ['office_message[body]' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.chat-product-context', 'Campus backpack');
        self::assertSelectorExists('form.chat-compose-form[action="'.$this->thread($this->seller).'"]');
        self::assertSelectorNotExists('.chat-message-product');
        self::assertSelectorTextContains('form.chat-compose-form', 'Write a message or select a photo or file.');
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
        $this->client->submitForm('Send', ['office_message[body]' => 'Is this still available?']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(1, '.chat-message-product');
    }

    public function testRepeatedContactOrStaleProductLinkDoesNotRepeatInquiry(): void
    {
        $this->client->loginUser($this->buyer);
        $staleUrl = $this->thread($this->seller);
        $this->client->request('GET', $staleUrl);
        $this->client->submitForm('Send', ['office_message[body]' => 'First inquiry.']);
        $this->client->request('GET', '/marketplace/'.$this->product->getId());
        $form = $this->client->getCrawler()->filter('form.marketplace-contact-form button[type="submit"]')->form();
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(303);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(1, '.chat-message-product');
        self::assertSelectorExists('form.chat-compose-form[action="'.$this->generalThread($this->seller).'"]');
        $this->client->submitForm('Send', ['office_message[body]' => 'Following up after contacting again.']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $this->client->request('GET', $staleUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(1, '.chat-message-product');
        $this->client->submitForm('Send', ['office_message[body]' => 'Following up from an old inquiry link.']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $messages = $this->manager->getRepository(OfficeMessage::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(3, $messages);
        self::assertSame($this->product->getId(), $messages[0]->getMarketplaceProduct()->getId());
        foreach (array_slice($messages, 1) as $message) {
            self::assertNull($message->getMarketplaceProduct());
            self::assertNull($message->getProductName());
        }
    }

    public function testPreviouslyOpenedInquiryFormCannotAttachDuplicateProduct(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->seller));
        $staleForm = $this->client->getCrawler()->selectButton('Send')->form(['office_message[body]' => 'A message from an older tab.']);
        $this->client->submitForm('Send', ['office_message[body]' => 'First inquiry from the current tab.']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $this->client->request('POST', $staleForm->getUri(), $staleForm->getPhpValues());
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $messages = $this->manager->getRepository(OfficeMessage::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $messages);
        self::assertSame($this->product->getId(), $messages[0]->getMarketplaceProduct()->getId());
        self::assertNull($messages[1]->getMarketplaceProduct());
        self::assertNull($messages[1]->getProductName());
        $this->client->followRedirect();
        self::assertSelectorCount(1, '.chat-message-product');
        self::assertSelectorTextContains('.office-chat-messages', 'A message from an older tab.');
    }

    public function testDifferentProductCanHaveItsOwnInitialInquiryInSameConversation(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->seller));
        $this->client->submitForm('Send', ['office_message[body]' => 'Is the backpack available?']);
        $secondProduct = $this->listing($this->seller, 'Scientific calculator');
        $this->client->request('GET', $this->thread($this->seller, $secondProduct));
        self::assertSelectorTextContains('.chat-product-context', 'Scientific calculator');
        self::assertSelectorCount(1, '.chat-message-product');
        $this->client->submitForm('Send', ['office_message[body]' => 'What about your calculator?']);
        self::assertResponseRedirects($this->generalThread($this->seller), 303);
        $messages = $this->manager->getRepository(OfficeMessage::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $messages);
        self::assertSame($this->product->getId(), $messages[0]->getMarketplaceProduct()->getId());
        self::assertSame($secondProduct->getId(), $messages[1]->getMarketplaceProduct()->getId());
        self::assertSame('Scientific calculator', $messages[1]->getProductName());
        $this->client->followRedirect();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(2, '.chat-message-product');
        $this->client->loginUser($this->seller);
        $this->client->request('GET', $this->generalThread($this->buyer));
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorCount(2, '.chat-message-product');
    }

    public function testSameProductCanStartAnInquiryForAnotherBuyer(): void
    {
        foreach ([$this->buyer, $this->other] as $buyer) {
            $this->client->loginUser($buyer);
            $this->client->request('GET', $this->thread($this->seller));
            self::assertSelectorTextContains('.chat-product-context', 'Campus backpack');
            self::assertSelectorNotExists('.chat-message-product');
            $this->client->submitForm('Send', ['office_message[body]' => 'Is this still available for '.$buyer->getFirstName().'?']);
            self::assertResponseRedirects($this->generalThread($this->seller), 303);
            $this->client->followRedirect();
            self::assertSelectorNotExists('.chat-product-context');
            self::assertSelectorCount(1, '.chat-message-product');
        }
        $messages = $this->manager->getRepository(OfficeMessage::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $messages);
        foreach ($messages as $message) {
            self::assertSame($this->product->getId(), $message->getMarketplaceProduct()->getId());
        }
    }

    public function testSenderRechecksPreviouslyPreparedInquiryMessagesBeforeSaving(): void
    {
        $initial = new OfficeMessage($this->buyer, $this->seller, $this->buyer->getFullName());
        $initial->associateMarketplaceProduct($this->product);
        $initial->setBody('The initial inquiry prepared before either message was saved.');
        $reply = new OfficeMessage($this->seller, $this->buyer, $this->seller->getFullName());
        $reply->associateMarketplaceProduct($this->product);
        $reply->setBody('The reply also prepared before either message was saved.');
        $sender = self::getContainer()->get(ChatMessageSender::class);
        $sender->send($initial);
        $sender->send($reply);
        $this->manager->clear();
        $messages = $this->manager->getRepository(OfficeMessage::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $messages);
        self::assertSame($this->product->getId(), $messages[0]->getMarketplaceProduct()->getId());
        self::assertSame('Campus backpack', $messages[0]->getProductName());
        self::assertSame('The initial inquiry prepared before either message was saved.', $messages[0]->getBody());
        self::assertNull($messages[1]->getMarketplaceProduct());
        self::assertNull($messages[1]->getProductName());
        self::assertSame('The reply also prepared before either message was saved.', $messages[1]->getBody());
        $notifications = $this->manager->getRepository(Notification::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $notifications);
        self::assertSame($this->generalThread($this->buyer), $notifications[0]->getLink());
        self::assertStringContainsString('Campus backpack', $notifications[0]->getBody());
        self::assertSame($this->generalThread($this->seller), $notifications[1]->getLink());
        self::assertStringNotContainsString('Product inquiry', $notifications[1]->getBody());
    }

    public function testHistoricalRepeatedProductCardsDisplayOnlyOnceWithoutLosingMessages(): void
    {
        $initial = new OfficeMessage($this->buyer, $this->seller, $this->buyer->getFullName());
        $initial->associateMarketplaceProduct($this->product);
        $initial->setBody('The original product inquiry.');
        $legacyReply = new OfficeMessage($this->seller, $this->buyer, $this->seller->getFullName());
        $legacyReply->associateMarketplaceProduct($this->product);
        $legacyReply->setBody('A reply saved before the fix.');
        $this->manager->persist($initial);
        $this->manager->persist($legacyReply);
        $this->manager->flush();
        foreach ([[$this->buyer, $this->seller], [$this->seller, $this->buyer]] as [$viewer, $recipient]) {
            $this->client->loginUser($viewer);
            $this->client->request('GET', $this->generalThread($recipient));
            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('.chat-product-context');
            self::assertSelectorCount(1, '.chat-message-product');
            self::assertSelectorTextContains('.office-chat-messages', 'The original product inquiry.');
            self::assertSelectorTextContains('.office-chat-messages', 'A reply saved before the fix.');
        }
        self::assertSame(2, $this->manager->getRepository(OfficeMessage::class)->count(['marketplaceProduct' => $this->product]));
    }

    public function testExistingProductCannotBeAttachedToAnUnrelatedConversation(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->other));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $this->thread($this->seller));
        $form = $this->client->getCrawler()->selectButton('Send')->form(['office_message[body]' => 'Forged inquiry']);
        $this->client->request('POST', $this->thread($this->other), $form->getPhpValues());
        self::assertResponseStatusCodeSame(403);
        $unrelated = $this->listing($this->other, 'Someone else\'s laptop');
        $this->client->request('GET', '/messages/'.$this->seller->getId().'?product='.$unrelated->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/messages?product='.$this->product->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
    }

    public function testMessageFormCannotOverrideSenderRecipientProductOrSnapshot(): void
    {
        $this->client->loginUser($this->buyer);
        $this->client->request('GET', $this->thread($this->seller));
        $form = $this->client->getCrawler()->selectButton('Send')->form(['office_message[body]' => 'Tampered inquiry']);
        $payload = $form->getPhpValues();
        $payload['office_message'] += [
            'sender' => $this->other->getId(), 'recipient' => $this->other->getId(),
            'marketplaceProduct' => 2147483647, 'productName' => 'Fake listing',
        ];
        $this->client->request('POST', $form->getUri(), $payload);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        $this->client->request('GET', $this->thread($this->seller));
        $this->client->submitForm('Send', ['office_message[body]' => 'Real inquiry']);
        self::assertResponseStatusCodeSame(303);
        $message = $this->manager->getRepository(OfficeMessage::class)->findOneBy([]);
        self::assertSame($this->buyer->getId(), $message->getSender()->getId());
        self::assertSame($this->seller->getId(), $message->getRecipient()->getId());
        self::assertSame($this->product->getId(), $message->getMarketplaceProduct()->getId());
        self::assertSame('Campus backpack', $message->getProductName());
    }

    public function testDeletedListingPreservesMessageSnapshotAndStaleNotificationStillOpensChat(): void
    {
        $this->client->loginUser($this->buyer);
        $staleUrl = $this->thread($this->seller);
        $this->client->request('GET', $staleUrl);
        $this->client->submitForm('Send', ['office_message[body]' => 'Please reserve this backpack.']);
        self::assertResponseStatusCodeSame(303);
        $this->manager->remove($this->manager->find(MarketplaceProduct::class, $this->product->getId()));
        $this->manager->flush();
        $this->manager->clear();
        $this->client->request('GET', $staleUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-product-context');
        self::assertSelectorTextContains('.chat-message-product', 'Campus backpack');
        self::assertSelectorTextContains('.chat-message-product', 'This listing is no longer available.');
        self::assertSelectorNotExists('.chat-message-product a');
        self::assertSelectorTextContains('.office-chat-messages', 'Please reserve this backpack.');
        $message = $this->manager->getRepository(OfficeMessage::class)->findOneBy([]);
        self::assertNull($message->getMarketplaceProduct());
        self::assertSame('Campus backpack', $message->getProductName());
    }

    public function testInquiryCannotPersistAfterItsListingWasDeletedWhileComposing(): void
    {
        $staleProduct = clone $this->product;
        $message = new OfficeMessage($this->buyer, $this->seller, $this->buyer->getFullName());
        $message->associateMarketplaceProduct($staleProduct);
        $message->setBody('I started composing before this listing was deleted.');
        $this->manager->remove($this->manager->find(MarketplaceProduct::class, $this->product->getId()));
        $this->manager->flush();
        try {
            self::getContainer()->get(ChatMessageSender::class)->send($message);
            self::fail('A deleted listing must not receive a new inquiry association.');
        } catch (\DomainException $error) {
            self::assertStringContainsString('This listing is no longer available', $error->getMessage());
        }
        self::assertTrue($this->manager->isOpen());
        self::assertSame(0, $this->manager->getRepository(OfficeMessage::class)->count([]));
        self::assertSame(0, $this->manager->getRepository(Notification::class)->count([]));
    }

    public function testOrdinaryChatRemainsUnassociatedWithProducts(): void
    {
        $this->client->loginUser($this->buyer);
        $url = $this->generalThread($this->seller);
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.chat-product-context');
        $this->client->submitForm('Send', ['office_message[body]' => 'A general conversation.']);
        self::assertResponseRedirects($url, 303);
        $message = $this->manager->getRepository(OfficeMessage::class)->findOneBy([]);
        self::assertNull($message->getMarketplaceProduct());
        self::assertNull($message->getProductName());
        $notification = $this->manager->getRepository(Notification::class)->findOneBy([]);
        self::assertSame($this->generalThread($this->buyer), $notification->getLink());
        $this->client->followRedirect();
        self::assertSelectorNotExists('.chat-message-product');
        self::assertSelectorTextContains('.office-chat-messages', 'A general conversation.');
    }

    private function thread(User $recipient, ?MarketplaceProduct $product = null): string
    {
        return $this->generalThread($recipient).'?product='.($product ?? $this->product)->getId();
    }

    private function generalThread(User $recipient): string
    {
        return '/messages/'.$recipient->getId();
    }

    private function person(string $email, string $firstName): User
    {
        $user = (new User())->setEmail($email)->setFirstName($firstName)->setLastName('Account')->setPassword('unused');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function listing(User $seller, string $name): MarketplaceProduct
    {
        $seller = $this->manager->find(User::class, $seller->getId());
        $product = (new MarketplaceProduct($seller))->setName($name)->setDescription('A product listed by a registered account.')
            ->setPrice('125.50')->setCategory(MarketplaceCategory::cases()[0]);
        $product->setImages([str_repeat('b', 32).'.png']);
        $product->approve($this->enterpriseHead());
        $this->manager->persist($product);
        $this->manager->flush();

        return $product;
    }
}
