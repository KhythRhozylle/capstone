<?php

namespace App\Tests\Controller;

use App\Entity\MarketplaceProduct;
use App\Entity\Notification;
use App\Entity\SasDirectorate;
use App\Entity\SasUnit;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use App\Enum\MarketplaceProductStatus;
use App\Service\MarketplaceImageStorage;
use App\Tests\Support\MarketplaceApprovalHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MarketplaceApprovalWorkflowTest extends WebTestCase
{
    use MarketplaceApprovalHelpers;

    private array $databaseEnvironment;
    private KernelBrowser $client;
    private EntityManagerInterface $manager;
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseEnvironment = [$_ENV['DATABASE_URL'] ?? null, $_SERVER['DATABASE_URL'] ?? null];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($this->manager))->createSchema($this->manager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        if (isset($this->manager) && $this->manager->isOpen()) {
            foreach ($this->manager->getRepository(MarketplaceProduct::class)->findAll() as $product) {
                foreach ($product->getImages() as $filename) {
                    $this->files[] = self::getContainer()->get(MarketplaceImageStorage::class)->path($filename);
                }
            }
        }
        foreach (array_unique($this->files) as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
        [$env, $server] = $this->databaseEnvironment;
        if (null === $env) { unset($_ENV['DATABASE_URL']); } else { $_ENV['DATABASE_URL'] = $env; }
        if (null === $server) { unset($_SERVER['DATABASE_URL']); } else { $_SERVER['DATABASE_URL'] = $server; }
    }

    public function testSubmittedProductStaysHiddenUntilTheEnterpriseHeadApprovesIt(): void
    {
        $head = $this->enterpriseHead();
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $buyer = $this->person('buyer@example.test', ['ROLE_STUDENT']);

        // 1. Seller submits through the existing marketplace form.
        $this->client->loginUser($seller);
        $product = $this->submitNewListing('Handmade tote bag');
        self::assertSame(MarketplaceProductStatus::Pending, $product->getStatus());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash, .alert, body', 'submitted for approval');
        self::assertSelectorTextContains('.marketplace-approval-notice', 'Pending Approval');
        self::assertSelectorNotExists('form[action$="/contact"]');

        // Seller tracks the status in "My listings".
        $this->client->request('GET', '/marketplace/sellers/'.$seller->getId());
        self::assertSelectorTextContains('.marketplace-card', 'Handmade tote bag');
        self::assertSelectorTextContains('.marketplace-card .marketplace-status', 'Pending Approval');

        // The SED Head is told a product needs approval, with a link to the review page.
        $notice = $this->notificationFor($head, 'Product awaiting approval');
        self::assertSame('/staff/marketplace-approvals/'.$product->getId(), $notice->getLink());
        self::assertNull($this->notificationFor($seller, 'Product awaiting approval', false));

        // 2. Nobody else can find, open, see photos of, or ask about it.
        $imageUrl = '/marketplace/'.$product->getId().'/images/'.$product->getImages()[0];
        $this->client->loginUser($buyer);
        $this->assertHiddenFromPublic($product, $imageUrl, $seller);
        $this->client->request('POST', '/marketplace/'.$product->getId().'/contact', ['_token' => $this->csrfToken('marketplace-contact-'.$product->getId())]);
        self::assertResponseStatusCodeSame(404);

        // 3. The Head reviews it from the dashboard: photos, details and seller information.
        $this->client->loginUser($head);
        $this->client->request('GET', '/staff');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-review-panel', 'Handmade tote bag');
        self::assertSelectorNotExists('.side-nav a[href="/staff/marketplace-approvals"]');
        // The Product approvals button lives in the marketplace header, left of "My listings".
        $this->client->request('GET', '/marketplace');
        $actions = $this->client->getCrawler()->filter('.marketplace-header-actions > a')->each(static fn ($node) => $node->attr('href'));
        self::assertSame(['/staff/marketplace-approvals', '/marketplace/sellers/'.$head->getId(), '/marketplace/new'], $actions);
        $this->client->request('GET', '/staff/marketplace-approvals');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-review-table', 'Handmade tote bag');
        $this->client->request('GET', '/staff/marketplace-approvals/'.$product->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-seller-panel', 'seller@example.test');
        self::assertSelectorTextContains('.marketplace-description', 'A useful product for campus life.');
        self::assertSelectorExists('.marketplace-main-image img[src="'.$imageUrl.'"]');
        $this->client->request('GET', $imageUrl);
        self::assertResponseIsSuccessful();

        // 4. Approve: the product appears in the existing marketplace without re-uploading.
        $this->client->request('GET', '/staff/marketplace-approvals/'.$product->getId());
        $this->client->submit($this->client->getCrawler()->filter('form.marketplace-approve-form')->form());
        self::assertResponseRedirects('/staff/marketplace-approvals', 303);
        $product = $this->reload($product);
        self::assertSame(MarketplaceProductStatus::Approved, $product->getStatus());
        self::assertSame($head->getId(), $product->getReviewedBy()?->getId());
        self::assertNotNull($product->getReviewedAt());
        self::assertSame('/marketplace/'.$product->getId(), $this->notificationFor($seller, 'Product approved')->getLink());

        $this->client->loginUser($buyer);
        $this->client->request('GET', '/marketplace');
        self::assertSame(['Handmade tote bag'], $this->names());
        $this->client->request('GET', '/marketplace/'.$product->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/marketplace/'.$product->getId().'/contact"]');
        self::assertSelectorNotExists('.marketplace-approval-notice');
        $this->client->request('GET', $imageUrl);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/search', ['q' => 'tote']);
        self::assertStringContainsString('Handmade tote bag', $this->client->getResponse()->getContent());

        // History shows the decision.
        $this->client->loginUser($head);
        $this->client->request('GET', '/staff/marketplace-approvals', ['status' => 'approved']);
        self::assertSelectorTextContains('.marketplace-review-table', 'Handmade tote bag');
        $this->client->request('GET', '/staff/marketplace-approvals');
        self::assertSelectorTextContains('.marketplace-review-table', 'No products are waiting for approval.');
    }

    public function testRejectionRequiresAReasonThatTheSellerSeesAndKeepsTheProductHidden(): void
    {
        $head = $this->enterpriseHead();
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $product = $this->submitNewListing('Unclear gadget');

        $this->client->loginUser($head);
        $this->client->request('GET', '/staff/marketplace-approvals/'.$product->getId());
        $form = $this->client->getCrawler()->filter('form.marketplace-reject-form')->form();
        $this->client->submit($form, ['marketplace_rejection[reason]' => '   ']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.marketplace-reject-form', 'Provide a reason');
        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($product)->getStatus());

        $form = $this->client->getCrawler()->filter('form.marketplace-reject-form')->form();
        $this->client->submit($form, ['marketplace_rejection[reason]' => 'Please add a clear photo of the product label.']);
        self::assertResponseRedirects('/staff/marketplace-approvals', 303);
        $product = $this->reload($product);
        self::assertSame(MarketplaceProductStatus::Rejected, $product->getStatus());
        self::assertSame('Please add a clear photo of the product label.', $product->getRejectionReason());

        $notice = $this->notificationFor($seller, 'Product rejected');
        self::assertStringContainsString('Please add a clear photo of the product label.', $notice->getBody());

        // Seller sees the reason; everyone else still cannot see the product.
        $this->client->loginUser($seller);
        $this->client->request('GET', '/marketplace/'.$product->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-approval-notice', 'Rejected');
        self::assertSelectorTextContains('.marketplace-rejection-reason', 'Please add a clear photo of the product label.');
        $this->client->loginUser($this->person('buyer@example.test', ['ROLE_STUDENT']));
        $this->assertHiddenFromPublic($product, '/marketplace/'.$product->getId().'/images/'.$product->getImages()[0], $seller);

        // History, and a reviewed product cannot be decided again.
        $this->client->loginUser($head);
        $this->client->request('GET', '/staff/marketplace-approvals', ['status' => 'rejected']);
        self::assertSelectorTextContains('.marketplace-review-table', 'Unclear gadget');
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/approve', [
            '_token' => $this->csrfToken('marketplace-approve-'.$product->getId()), 'version' => $product->getUpdatedAt()->format('U'),
        ]);
        self::assertSame(MarketplaceProductStatus::Rejected, $this->reload($product)->getStatus());

        // Editing a rejected listing resubmits it for approval and clears the old decision.
        $this->client->loginUser($seller);
        $this->client->request('GET', '/marketplace/'.$product->getId().'/edit');
        $this->submitListing(['name' => 'Labelled gadget']);
        self::assertResponseRedirects('/marketplace/'.$product->getId(), 303);
        $product = $this->reload($product);
        self::assertSame(MarketplaceProductStatus::Pending, $product->getStatus());
        self::assertNull($product->getRejectionReason());
        self::assertNotNull($this->notificationFor($head, 'Product awaiting approval: Labelled gadget'));
    }

    public function testHeaderUsesIconButtonsAndTheFilterIconOpensAWorkingFilterForm(): void
    {
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $this->approveListing($this->submitNewListing('Blue notebook'));
        $this->approveListing($this->submitNewListing('Red pen'));

        $this->client->request('GET', '/marketplace');
        self::assertSelectorExists('.marketplace-header-actions a.marketplace-icon-btn[href="/marketplace/new"][aria-label="Create listing"] svg');
        self::assertSelectorTextNotContains('.marketplace-header-actions', 'Create listing');
        self::assertSelectorExists('.marketplace-header-actions a[href="/marketplace/new"] + details.marketplace-filter-menu > summary[aria-label="Filter products"] svg');
        self::assertSelectorNotExists('details.marketplace-filter-menu[open]');
        self::assertSelectorNotExists('.marketplace-filter-dot');
        self::assertSelectorNotExists('.page-header + section.marketplace-filters');

        $form = $this->client->getCrawler()->filter('details.marketplace-filter-menu form[role="search"]')->form(['q' => 'notebook']);
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertSame(['Blue notebook'], $this->names());
        self::assertSelectorExists('.marketplace-filter-dot');
        self::assertSelectorExists('details.marketplace-filter-menu input[name="q"][value="notebook"]');
    }

    public function testEditingAnApprovedListingSendsItBackForApproval(): void
    {
        $this->enterpriseHead();
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $product = $this->approveListing($this->submitNewListing('Campus mug'));

        $this->client->request('GET', '/marketplace/'.$product->getId().'/edit');
        $this->submitListing(['name' => 'Campus mug with lid']);
        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($product)->getStatus());
        $this->client->loginUser($this->person('buyer@example.test', ['ROLE_STUDENT']));
        $this->client->request('GET', '/marketplace');
        self::assertSame([], $this->names());
    }

    public static function unauthorizedReviewers(): iterable
    {
        yield 'student' => [['ROLE_STUDENT'], null];
        yield 'employee' => [['ROLE_EMPLOYEE'], null];
        yield 'staff' => [['ROLE_STAFF'], null];
        yield 'guidance' => [['ROLE_GUIDANCE'], null];
        yield 'director' => [['ROLE_SWS_DIRECTOR', 'ROLE_STAFF'], null];
        yield 'vpsas' => [['ROLE_VPSAS'], null];
        yield 'admin' => [['ROLE_ADMIN', 'ROLE_STAFF'], null];
        yield 'head of another unit' => [['ROLE_UNIT_HEAD', 'ROLE_STAFF'], 'SPORT'];
        yield 'enterprise staff who is not the head' => [['ROLE_STAFF'], 'ENT'];
    }

    #[DataProvider('unauthorizedReviewers')]
    public function testOnlyTheEnterpriseHeadCanReviewProducts(array $roles, ?string $unitCode): void
    {
        $this->enterpriseHead();
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $product = $this->submitNewListing('Pending snack box');

        $other = $this->person('other@example.test', $roles, $unitCode);
        $this->client->loginUser($other);
        $this->client->request('GET', '/marketplace');
        self::assertSelectorNotExists('.marketplace-header-actions a[href="/staff/marketplace-approvals"]');
        $this->client->request('GET', '/staff/marketplace-approvals');
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        $this->client->request('GET', '/staff/marketplace-approvals/'.$product->getId());
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/approve', [
            '_token' => $this->csrfToken('marketplace-approve-'.$product->getId()), 'version' => $product->getUpdatedAt()->format('U'),
        ]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/reject', ['marketplace_rejection' => ['reason' => 'Forged']]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);
        $this->client->request('GET', '/marketplace/'.$product->getId());
        self::assertResponseStatusCodeSame(404);
        if (\in_array('ROLE_STAFF', $other->getRoles(), true)) {
            $this->client->request('GET', '/staff');
            self::assertSelectorNotExists('.marketplace-review-panel');
            self::assertSelectorNotExists('a[href="/staff/marketplace-approvals"]');
        }

        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($product)->getStatus());
    }

    public function testSellersIncludingTheHeadCannotApproveTheirOwnProducts(): void
    {
        $head = $this->enterpriseHead();
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $product = $this->submitNewListing('Self-approved poster');
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/approve', [
            '_token' => $this->csrfToken('marketplace-approve-'.$product->getId()),
        ]);
        self::assertContains($this->client->getResponse()->getStatusCode(), [302, 403]);

        // The Head may sell too, but cannot approve their own listing and is not asked to.
        $this->client->loginUser($head);
        $own = $this->submitNewListing('Head’s own product');
        self::assertNull($this->notificationFor($head, 'Product awaiting approval: Head’s own product', false));
        $this->client->request('GET', '/staff/marketplace-approvals/'.$own->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-review-actions', 'You cannot approve or reject your own product listing.');
        self::assertSelectorNotExists('form.marketplace-approve-form');
        $this->client->request('POST', '/staff/marketplace-approvals/'.$own->getId().'/approve', [
            '_token' => $this->csrfToken('marketplace-approve-'.$own->getId()), 'version' => $own->getUpdatedAt()->format('U'),
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($own)->getStatus());
        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($product)->getStatus());
    }

    public function testDecisionsRequireAValidTokenAndTheLatestVersionOfTheListing(): void
    {
        $head = $this->enterpriseHead();
        $this->client->loginUser($this->person('seller@example.test', ['ROLE_STUDENT']));
        $product = $this->submitNewListing('Changing listing');

        $this->client->loginUser($head);
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/approve', ['_token' => 'invalid', 'version' => $product->getUpdatedAt()->format('U')]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/staff/marketplace-approvals/'.$product->getId().'/approve', [
            '_token' => $this->csrfToken('marketplace-approve-'.$product->getId()), 'version' => (string) ($product->getUpdatedAt()->getTimestamp() - 60),
        ]);
        self::assertResponseRedirects('/staff/marketplace-approvals/'.$product->getId(), 303);
        $this->client->followRedirect();
        self::assertStringContainsString('updated this listing while you were reviewing it', $this->client->getResponse()->getContent());
        self::assertSame(MarketplaceProductStatus::Pending, $this->reload($product)->getStatus());
        $this->client->request('GET', '/staff/marketplace-approvals', ['status' => 'invented']);
        self::assertResponseStatusCodeSame(422);
    }

    private function assertHiddenFromPublic(MarketplaceProduct $product, string $imageUrl, User $seller): void
    {
        $this->client->request('GET', '/marketplace');
        self::assertNotContains($product->getName(), $this->names());
        $this->client->request('GET', '/marketplace', ['q' => $product->getName()]);
        self::assertSame([], $this->names());
        $this->client->request('GET', '/marketplace/sellers/'.$seller->getId());
        self::assertSame([], $this->names());
        $this->client->request('GET', '/marketplace/'.$product->getId());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $imageUrl);
        self::assertResponseStatusCodeSame(404);
    }

    private function person(string $email, array $roles, ?string $unitCode = null): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Campus')->setLastName('Member')->setRoles($roles)->setPassword('private-test-password');
        if (null !== $unitCode) {
            $unit = $this->manager->getRepository(SasUnit::class)->findOneBy(['code' => $unitCode]);
            if (null === $unit) {
                $directorate = $this->manager->getRepository(SasDirectorate::class)->findOneBy(['code' => 'SWS']) ?? new SasDirectorate('SWS', 'Student Welfare Services');
                $this->manager->persist($directorate);
                $unit = new SasUnit($unitCode, $unitCode.' unit', $directorate);
                $this->manager->persist($unit);
            }
            $user->setStaffUnit($unit);
        }
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function submitNewListing(string $name): MarketplaceProduct
    {
        $this->client->request('GET', '/marketplace/new');
        self::assertResponseIsSuccessful();
        $this->submitListing(['name' => $name], [$this->upload()]);
        self::assertResponseStatusCodeSame(303);
        $product = $this->manager->getRepository(MarketplaceProduct::class)->findOneBy(['name' => $name]);
        self::assertNotNull($product);

        return $product;
    }

    private function submitListing(array $overrides, array $uploads = []): void
    {
        $form = $this->client->getCrawler()->filter('form[name="marketplace_product"]')->form();
        $values = $form->getPhpValues();
        $details = $values['marketplace_product'] ?? [];
        foreach (['name' => 'Test product', 'description' => 'A useful product for campus life.', 'price' => '175.50', 'category' => MarketplaceCategory::cases()[0]->value] as $field => $default) {
            if (!isset($details[$field]) || '' === $details[$field]) { $details[$field] = $default; }
        }
        $values['marketplace_product'] = array_replace($details, $overrides);
        unset($values['marketplace_product']['images']);
        $this->client->request('POST', $form->getUri(), $values, $uploads ? ['marketplace_product' => ['images' => $uploads]] : []);
    }

    private function reload(MarketplaceProduct $product): MarketplaceProduct
    {
        $this->manager->clear();

        return $this->manager->find(MarketplaceProduct::class, $product->getId());
    }

    private function notificationFor(User $recipient, string $titlePrefix, bool $required = true): ?Notification
    {
        foreach ($this->manager->getRepository(Notification::class)->findBy(['recipient' => $recipient->getId()], ['id' => 'DESC']) as $notification) {
            if (str_starts_with($notification->getTitle(), $titlePrefix)) {
                return $notification;
            }
        }
        if ($required) {
            self::fail('Missing notification "'.$titlePrefix.'" for '.$recipient->getEmail());
        }

        return null;
    }

    /** @return list<string> */
    private function names(): array
    {
        return $this->client->getCrawler()->filter('.marketplace-card h2 a')->each(static fn ($node) => $node->text());
    }

    private function csrfToken(string $id): string
    {
        // Tokens live in the session of the user who is currently logged in.
        $this->client->request('GET', '/marketplace');
        $requests = self::getContainer()->get('request_stack');
        $requests->push($this->client->getRequest());
        try {
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
            $this->client->getRequest()->getSession()->save();

            return $token;
        } finally {
            $requests->pop();
        }
    }

    private function upload(string $name = 'photo.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'market');
        file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBz0AAAAASUVORK5CYII='));
        $this->files[] = $path;

        return new UploadedFile($path, $name, 'image/png', null, true);
    }
}
