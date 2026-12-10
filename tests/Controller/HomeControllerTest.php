<?php

namespace App\Tests\Controller;

use App\DataFixtures\AppFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class HomeControllerTest extends WebTestCase
{
    private ?string $databaseUrl = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Self-contained: an in-memory database filled with the standard fixtures, like the other controller suites.
        $this->databaseUrl = $_ENV['DATABASE_URL'] ?? null;
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///:memory:';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (null === $this->databaseUrl) {
            unset($_ENV['DATABASE_URL'], $_SERVER['DATABASE_URL']);
        } else {
            $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = $this->databaseUrl;
        }
    }

    private function client(): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        $client = static::createClient();
        $client->disableReboot();
        $manager = static::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($manager))->createSchema($manager->getMetadataFactory()->getAllMetadata());
        static::getContainer()->get(AppFixtures::class)->load($manager);

        return $client;
    }

    public function testLandingPageRendersAllSections(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        foreach (['welcome', 'about', 'campuses', 'people', 'services', 'announcements', 'team'] as $section) {
            self::assertCount(1, $crawler->filter('section#'.$section), \sprintf('Missing section "%s".', $section));
        }
        self::assertSelectorExists('.landing-nav a[href="/contact"]');
        foreach (['Home' => 'welcome', 'About' => 'about', 'Team' => 'team'] as $label => $section) {
            self::assertSame($label, $crawler->filter('.landing-nav a[href="/#'.$section.'"]')->text());
        }
        self::assertStringNotContainsString('NORSU-SAS Insight', $crawler->filter('.landing-nav')->text());
        self::assertSelectorExists('#welcome .hero-emblem > img.hero-logo[width="240"]');
        self::assertSelectorExists('#people .org-tilt[data-controller="tilt"] .org-glass > img');
        self::assertSelectorNotExists('#contact');
        self::assertSelectorExists('#people img.org-chart-image');
        self::assertSelectorNotExists('.module-grid');
        self::assertSame(
            ['Appointments', 'Enterprise Marketplace', 'Document Tracking and Monitoring', 'Documentation Guide', 'File Reports and Incidents'],
            $crawler->filter('.highlights-grid .highlight-card h3')->each(static fn ($heading): string => $heading->text()),
        );
        self::assertStringNotContainsString('Submit a concern or complaint', $crawler->filter('.highlights-grid')->text());
    }

    public function testSignInButtonsOpenTheMorphingLoginModal(): void
    {
        $client = $this->client();
        $crawler = $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('a[data-action="login-morph#open"][href="/login"]:not(.highlight-btn)'));
        self::assertCount(5, $crawler->filter('.highlights-grid a.highlight-btn[data-action="login-morph#open"][href="/login"]'));
        self::assertSelectorExists('#login-modal[hidden] form[action="/login"] input[name="_csrf_token"]');
    }

    public function testLoginPageStillWorksWithoutJavaScript(): void
    {
        $client = $this->client();
        $client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.login-tilt form[action="/login"] input[name="_password"]');
    }
}
