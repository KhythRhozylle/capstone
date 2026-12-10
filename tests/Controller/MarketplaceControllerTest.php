<?php

namespace App\Tests\Controller;

use App\Entity\MarketplaceProduct;
use App\Entity\User;
use App\Enum\MarketplaceCategory;
use App\Service\MarketplaceImageStorage;
use App\Tests\Support\MarketplaceApprovalHelpers;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

class MarketplaceControllerTest extends WebTestCase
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

    public static function roles(): iterable
    {
        foreach (['ROLE_USER', 'ROLE_STUDENT', 'ROLE_STAFF', 'ROLE_GUIDANCE', 'ROLE_DIRECTOR', 'ROLE_VPSAS_SECRETARIAT', 'ROLE_VPSAS', 'ROLE_ADMIN'] as $role) {
            yield $role => [$role];
        }
    }

    #[DataProvider('roles')]
    public function testEveryRegisteredRoleCanBrowseCreateAndManageItsOwnListing(string $role): void
    {
        $owner = $this->person('owner@example.test', [$role]);
        $this->client->loginUser($owner);
        $this->client->request('GET', '/marketplace');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Enterprise Marketplace');
        self::assertSelectorExists('.side-nav a[href="/marketplace"][aria-current="page"]');
        self::assertCount(1, $this->client->getCrawler()->filter('.side-nav a[href="/marketplace"]'));

        $product = $this->publish('Campus bag');
        self::assertSame($owner->getId(), $product->getSeller()->getId());
        self::assertSame('175.50', $product->getPrice());
        self::assertCount(1, $product->getImages());
        self::assertInstanceOf(\DateTimeImmutable::class, $product->getCreatedAt());
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Campus bag');
        self::assertSelectorExists('a[href="/marketplace/'.$product->getId().'/edit"]');
        self::assertSelectorExists('dialog form[action$="/delete"]');
        self::assertSelectorNotExists('form[action$="/contact"]');

        $this->client->request('GET', '/marketplace/'.$product->getId().'/edit');
        $this->submitListing(['name' => 'Updated campus bag', 'price' => '199.99']);
        self::assertResponseRedirects('/marketplace/'.$product->getId(), 303);
        $product = $this->manager->find(MarketplaceProduct::class, $product->getId());
        self::assertSame('Updated campus bag', $product->getName());
        self::assertSame('199.99', $product->getPrice());
        self::assertSame($owner->getId(), $product->getSeller()->getId());
        self::assertCount(1, $product->getImages());

        $this->client->followRedirect();
        $id = $product->getId();
        $imagePath = self::getContainer()->get(MarketplaceImageStorage::class)->path($product->getImages()[0]);
        self::assertFileExists($imagePath);
        $form = $this->client->getCrawler()->filter('form[action$="/delete"]')->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/marketplace', 303);
        self::assertNull($this->manager->find(MarketplaceProduct::class, $id));
        self::assertFileDoesNotExist($imagePath);
    }

    public function testOtherAccountsIncludingAdministratorsCannotModifyAnotherSellersListing(): void
    {
        $seller = $this->person('seller@example.test', ['ROLE_STUDENT']);
        $this->client->loginUser($seller);
        $product = $this->approveListing($this->publish('Protected listing'));
        $id = $product->getId();
        foreach (['ROLE_USER', 'ROLE_STUDENT', 'ROLE_STAFF', 'ROLE_VPSAS', 'ROLE_ADMIN'] as $index => $role) {
            $buyer = $this->person('buyer'.$index.'@example.test', [$role]);
            $this->client->loginUser($buyer);
            $this->client->request('GET', '/marketplace/'.$id);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('form[action="/marketplace/'.$id.'/contact"]');
            self::assertSelectorNotExists('a[href="/marketplace/'.$id.'/edit"]');
            self::assertSelectorNotExists('form[action="/marketplace/'.$id.'/delete"]');
            $this->client->request('GET', '/marketplace/'.$id.'/edit');
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', '/marketplace/'.$id.'/edit', ['marketplace_product' => ['name' => 'Forged']]);
            self::assertResponseStatusCodeSame(403);
            $token = $this->csrfToken('marketplace-delete-'.$id);
            $this->client->request('POST', '/marketplace/'.$id.'/delete', ['_token' => $token]);
            self::assertResponseStatusCodeSame(403);
            $product = $this->manager->find(MarketplaceProduct::class, $product->getId());
            self::assertSame('Protected listing', $product->getName());
            self::assertSame($seller->getId(), $product->getSeller()->getId());
        }
    }

    public function testFormsRejectCsrfAndSellerOwnershipInjection(): void
    {
        $owner = $this->person('owner@example.test');
        $other = $this->person('other@example.test');
        $this->client->loginUser($owner);
        $this->client->request('GET', '/marketplace/new?seller='.$other->getId());
        $this->submitListing(['name' => 'Forged seller', 'seller' => $other->getId()], [$this->upload()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->manager->getRepository(MarketplaceProduct::class)->count([]));
        $this->client->request('GET', '/marketplace/new');
        $this->submitListing(['name' => 'Invalid token', '_token' => 'invalid'], [$this->upload()]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->manager->getRepository(MarketplaceProduct::class)->count([]));

        $product = $this->publish('Owner listing');
        $this->client->request('POST', '/marketplace/'.$product->getId().'/delete', ['_token' => 'invalid']);
        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->manager->find(MarketplaceProduct::class, $product->getId()));
        $this->client->request('GET', '/marketplace/'.$product->getId().'/delete');
        self::assertResponseStatusCodeSame(405);
    }

    public function testSearchCategoryPriceRangeNewestOrderAndPaginationUseStoredProducts(): void
    {
        $seller = $this->person('seller@example.test');
        $categories = MarketplaceCategory::cases();
        $this->seed($seller, 'Old laptop', '350.00', $categories[0], '2026-01-01');
        $this->seed($seller, 'New laptop', '600.00', $categories[0], '2026-02-01');
        $this->seed($seller, 'Cable', '150.00', $categories[1], '2026-03-01', 'A laptop charger cable');
        $this->seed($seller, 'Literal 50%_off', '200.00', $categories[0], '2026-04-01');
        $this->client->loginUser($this->person('buyer@example.test', ['ROLE_STUDENT']));
        $this->client->request('GET', '/marketplace', ['q' => 'LAPTOP', 'category' => $categories[0]->value, 'minPrice' => '300', 'maxPrice' => '650']);
        self::assertResponseIsSuccessful();
        self::assertSame(['New laptop', 'Old laptop'], $this->names());
        $this->client->request('GET', '/marketplace', ['q' => 'charger']);
        self::assertSame(['Cable'], $this->names());
        $this->client->request('GET', '/marketplace', ['q' => '%_']);
        self::assertSame(['Literal 50%_off'], $this->names());
        $this->client->request('GET', '/marketplace', ['q' => 'not available']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.marketplace-empty', 'No matching products');

        for ($i = 0; $i < 30; ++$i) {
            $this->seed($seller, 'Page item '.$i, '1.00', $categories[0], '2026-05-01');
        }
        $this->client->request('GET', '/marketplace');
        $firstPage = $this->names();
        self::assertGreaterThan(0, count($firstPage));
        self::assertLessThan(34, count($firstPage));
        $this->client->request('GET', '/marketplace', ['page' => 2]);
        self::assertResponseIsSuccessful();
        self::assertNotEmpty($this->names());
        self::assertSame([], array_intersect($firstPage, $this->names()));
    }

    public function testInvalidDetailsPricesAndFiltersCannotBeSavedOrQueried(): void
    {
        $this->client->loginUser($this->person('seller@example.test'));
        foreach ([
            ['name' => ' '], ['description' => ' '], ['price' => '-1'], ['price' => '100000000.00'],
            ['price' => 'not money'], ['price' => '10.999'], ['category' => 'invented'],
        ] as $invalid) {
            $this->client->request('GET', '/marketplace/new');
            $this->submitListing($invalid, [$this->upload()]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(0, $this->manager->getRepository(MarketplaceProduct::class)->count([]));
        }
        foreach ([
            ['minPrice' => '-1'], ['maxPrice' => 'bad'], ['minPrice' => '50', 'maxPrice' => '10'],
            ['page' => '0'], ['category' => 'invented'],
        ] as $invalid) {
            $this->client->request('GET', '/marketplace', $invalid);
            self::assertResponseStatusCodeSame(422);
        }
    }

    public function testImageValidationReplacementAndPrivateDelivery(): void
    {
        $owner = $this->person('seller@example.test');
        $this->client->loginUser($owner);
        $this->client->request('GET', '/marketplace/new');
        $this->submitListing([]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/marketplace/new');
        $bad = $this->temporaryFile('<script>not an image</script>');
        $this->submitListing([], [new UploadedFile($bad, 'photo.png', 'image/png', null, true)]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/marketplace/new');
        $this->submitListing([], array_map(fn () => $this->upload(), range(1, 7)));
        self::assertResponseStatusCodeSame(422);

        $product = $this->publish('Photo listing', [$this->upload('dangerous.php'), $this->upload()]);
        self::assertCount(2, $product->getImages());
        foreach ($product->getImages() as $filename) {
            self::assertMatchesRegularExpression('/^[a-f0-9]{32}\.png$/D', $filename);
        }
        $oldFilename = $product->getImages()[0];
        $oldPath = self::getContainer()->get(MarketplaceImageStorage::class)->path($oldFilename);
        $this->client->request('GET', '/marketplace/'.$product->getId().'/edit');
        $this->submitListing(['removeImages' => [$oldFilename]], [$this->upload()]);
        self::assertResponseRedirects('/marketplace/'.$product->getId(), 303);
        $product = $this->manager->find(MarketplaceProduct::class, $product->getId());
        self::assertCount(2, $product->getImages());
        self::assertNotContains($oldFilename, $product->getImages());
        self::assertFileDoesNotExist($oldPath);
        $this->client->followRedirect();
        $imageUrl = $this->client->getCrawler()->filter('.marketplace-main-image img')->attr('src');
        $this->client->request('GET', $imageUrl);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertStringContainsString('private', $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->loginUser($this->person('buyer@example.test'));
        $this->client->request('GET', $imageUrl);
        self::assertResponseStatusCodeSame(404, 'Photos of a listing awaiting approval stay private to its seller and reviewer.');
        $this->approveListing($product);
        $this->client->request('GET', $imageUrl);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', str_replace($product->getImages()[0], str_repeat('f', 32).'.png', $imageUrl));
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/logout');
        $this->client->request('GET', $imageUrl);
        self::assertResponseRedirects('http://localhost/login');
    }

    public function testEmbeddedProductImagesWorkWithoutWeakeningTheBrowserSessionGuard(): void
    {
        $owner = $this->person('seller@example.test');
        $this->client->loginUser($owner);
        $product = $this->publish('Session-protected photo');
        $this->approveListing($product);
        $this->client->followRedirect();
        $imageUrl = $this->client->getCrawler()->filter('.marketplace-main-image img')->attr('src');
        $this->client->loginUser($owner, tokenAttributes: ['_browser_session' => str_repeat('c', 64)]);
        $this->client->request('GET', $imageUrl, server: ['HTTP_SEC_FETCH_DEST' => 'image']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $this->client->request('GET', '/marketplace', server: ['HTTP_SEC_FETCH_DEST' => 'image']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-browser-session-bridge]');
        self::assertSelectorNotExists('.marketplace-grid');
        $this->client->request('GET', '/marketplace', server: ['HTTP_X_BROWSER_SESSION' => str_repeat('c', 64)]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.marketplace-card');
    }

    public function testSellerProfileExposesOnlyPublicIdentityAndItsOwnListings(): void
    {
        $seller = $this->person('private-seller@example.test');
        $other = $this->person('private-buyer@example.test');
        $this->seed($seller, 'Seller product', '1.00');
        $this->seed($other, 'Other product', '2.00');
        $this->client->loginUser($other);
        $this->client->request('GET', '/marketplace/sellers/'.$seller->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Seller product'], $this->names());
        self::assertSelectorTextContains('.marketplace-profile-card', $seller->getFullName());
        self::assertStringNotContainsString($seller->getEmail(), $this->client->getResponse()->getContent());
        self::assertStringNotContainsString($seller->getPassword(), $this->client->getResponse()->getContent());
    }

    public function testAnonymousUsersCannotAccessAnyMarketplaceEndpoint(): void
    {
        foreach (['/marketplace', '/marketplace/new', '/marketplace/1', '/marketplace/1/edit', '/marketplace/sellers/1'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('http://localhost/login');
        }
        foreach (['/marketplace/new', '/marketplace/1/edit', '/marketplace/1/delete', '/marketplace/1/contact'] as $path) {
            $this->client->request('POST', $path);
            self::assertResponseRedirects('http://localhost/login');
        }
    }

    private function person(string $email, array $roles = ['ROLE_USER']): User
    {
        $user = (new User())->setEmail($email)->setFirstName('Campus')->setLastName('Member')
            ->setRoles($roles)->setPassword('private-test-password');
        $this->manager->persist($user);
        $this->manager->flush();

        return $user;
    }

    private function publish(string $name, ?array $uploads = null): MarketplaceProduct
    {
        $this->client->request('GET', '/marketplace/new');
        self::assertResponseIsSuccessful();
        $this->submitListing(['name' => $name], $uploads ?? [$this->upload()]);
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

    private function seed(User $seller, string $name, string $price, ?MarketplaceCategory $category = null, string $date = '2026-01-01', string $description = 'Test product details'): MarketplaceProduct
    {
        $seller = $this->manager->find(User::class, $seller->getId());
        $product = (new MarketplaceProduct($seller))->setName($name)->setDescription($description)
            ->setPrice($price)->setCategory($category ?? MarketplaceCategory::cases()[0]);
        $product->setImages([bin2hex(random_bytes(16)).'.png']);
        (new \ReflectionProperty(MarketplaceProduct::class, 'createdAt'))->setValue($product, new \DateTimeImmutable($date));
        $product->approve($this->enterpriseHead());
        $this->manager->persist($product);
        $this->manager->flush();

        return $product;
    }

    private function csrfToken(string $id): string
    {
        $requests = self::getContainer()->get('request_stack');
        $requests->push($this->client->getRequest());
        try {
            return self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
        } finally {
            $requests->pop();
        }
    }

    private function names(): array
    {
        return $this->client->getCrawler()->filter('.marketplace-card h2 a')->each(static fn ($node) => $node->text());
    }

    private function upload(string $name = 'photo.png'): UploadedFile
    {
        $path = $this->temporaryFile(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBz0AAAAASUVORK5CYII='));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'marketplace-test-');
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }
}
