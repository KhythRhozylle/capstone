<?php

namespace App\Tests\Controller;

use App\Entity\SasDirectorate;
use App\Repository\AnnouncementRepository;
use App\Repository\CampusRepository;
use App\Repository\SasDirectorateRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Asset\Packages;
use Symfony\Component\DomCrawler\Crawler;

class StudentServicesLandingTest extends WebTestCase
{
    public function testServiceCardsLinkToTheirOwnPages(): void
    {
        $crawler = $this->requestHome([
            new SasDirectorate('SDS', 'Student Development Services'),
            new SasDirectorate('SWS', 'Student Welfare Services'),
            new SasDirectorate('ISPS', 'Institutional Student Programs & Services'),
        ]);

        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('#services .service-card'));
        self::assertSame(['/sds', '/sws', '/isps'], $crawler->filter('#services a.service-more')->each(
            static fn (Crawler $link): string => $link->attr('href'),
        ));
        self::assertSame(
            ['Student Development Services', 'Student Welfare Services', 'Institutional Student Programs & Services'],
            $crawler->filter('#services .service-card h3')->each(static fn (Crawler $heading): string => $heading->text()),
        );
        self::assertSame(
            static::getContainer()->get(Packages::class)->getUrl('images/office.jpg'),
            $crawler->filter('#services .services-banner > img')->attr('src'),
        );
        foreach ($crawler->filter('#services a.service-more') as $link) {
            self::assertStringContainsString('More', trim($link->textContent));
        }
    }

    public function testServiceLinksRemainVisibleWhenTheDirectorateDirectoryIsEmpty(): void
    {
        $crawler = $this->requestHome();

        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('#services .service-card'));
        self::assertSame(['/sds', '/sws', '/isps'], $crawler->filter('#services a.service-more')->each(
            static fn (Crawler $link): string => $link->attr('href'),
        ));
        self::assertSame(
            static::getContainer()->get(Packages::class)->getUrl('images/office.jpg'),
            $crawler->filter('#services .services-banner > img')->attr('src'),
        );
        self::assertSelectorNotExists('#services .landing-empty');
    }

    public function testTeamShowsTheThreeNamedMembersWithTheirPhotos(): void
    {
        $crawler = $this->requestHome();

        self::assertResponseIsSuccessful();
        self::assertSame(['Khyth Rhozylle S. Ovalo', 'Rain Virenesse Credo', 'Bea Lyn C. Pacunla'], $crawler->filter('#team .team-member h3')->each(
            static fn (Crawler $heading): string => $heading->text(),
        ));
        $packages = static::getContainer()->get(Packages::class);
        self::assertSame(
            array_map($packages->getUrl(...), ['images/team/khyth-ovalo.jpg', 'images/team/rain-credo.jpg', 'images/team/bea-pacunla.jpg']),
            $crawler->filter('#team .team-card .team-photo-image[alt=""]')->each(static fn (Crawler $photo): string => $photo->attr('src')),
        );
        self::assertCount(3, $crawler->filter('#team .team-card .team-card-caption h3'));
        self::assertCount(3, $crawler->filter('#team .team-card-panel[aria-hidden="true"]'));
        foreach (['khyth-ovalo', 'rain-credo', 'bea-pacunla'] as $file) {
            self::assertFileExists(static::getContainer()->getParameter('kernel.project_dir').'/public/images/team/'.$file.'.jpg');
        }
    }

    /**
     * @param list<SasDirectorate> $directorateList
     */
    private function requestHome(array $directorateList = []): Crawler
    {
        $client = static::createClient();

        $campuses = $this->createStub(CampusRepository::class);
        $campuses->method('findBy')->willReturn([]);
        $directorates = $this->createStub(SasDirectorateRepository::class);
        $directorates->method('findBy')->willReturn($directorateList);
        $announcements = $this->createStub(AnnouncementRepository::class);
        $announcements->method('latestUniversityWide')->willReturn([]);
        $container = static::getContainer();
        $container->set(CampusRepository::class, $campuses);
        $container->set(SasDirectorateRepository::class, $directorates);
        $container->set(AnnouncementRepository::class, $announcements);

        return $client->request('GET', '/');
    }
}
