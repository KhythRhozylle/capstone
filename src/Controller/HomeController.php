<?php

namespace App\Controller;

use App\Entity\User;
use App\Repository\AnnouncementRepository;
use App\Repository\CampusRepository;
use App\Repository\SasDirectorateRepository;
use App\Service\StudentServiceCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class HomeController extends AbstractController
{
    /** People shown in the "Meet the SAS team" section, in display order. */
    private const TEAM = [
        ['name' => 'Khyth Rhozylle S. Ovalo', 'photo' => 'images/team/khyth-ovalo.jpg'],
        ['name' => 'Rain Virenesse Credo', 'photo' => 'images/team/rain-credo.jpg'],
        ['name' => 'Bea Lyn C. Pacunla', 'photo' => 'images/team/bea-pacunla.jpg'],
    ];

    /** Photos used for campuses that have no picture of their own yet. */
    private const FALLBACK_CAMPUS_IMAGES = ['images/newlogin.jpeg', 'images/login-building.jpg'];

    #[Route('/', name: 'app_home')]
    public function index(
        #[CurrentUser] ?User $user,
        CampusRepository $campuses,
        SasDirectorateRepository $directorates,
        AnnouncementRepository $announcements,
        StudentServiceCatalog $serviceCatalog,
        #[Autowire('%kernel.project_dir%')] string $projectDir,
    ): Response {
        if ($user instanceof User) {
            if ($this->isGranted('ROLE_PUBLICATION')) {
                return $this->redirectToRoute('staff_announcements');
            }

            if ($user->isStudent() || $user->isEmployee()) {
                return $this->redirectToRoute('portal_dashboard');
            }

            if ($this->isGranted('ROLE_VPSAS')) {
                return $this->redirectToRoute('vpsas_dashboard');
            }

            if ($this->isGranted('ROLE_GUIDANCE')) {
                return $this->redirectToRoute('staff_dashboard');
            }

            if ($user->isStaff()) {
                return $this->redirectToRoute('staff_dashboard');
            }
        }

        $campusList = $campuses->findBy([], ['id' => 'ASC']);

        // A campus picture is public/images/campuses/<code>.jpg (e.g. main.jpg, bais1.jpg).
        $slides = [];
        foreach ($campusList as $i => $campus) {
            $own = 'images/campuses/'.strtolower($campus->getCode()).'.jpg';
            $slides[] = [
                'campus' => $campus,
                'image' => is_file($projectDir.'/public/'.$own) ? $own : self::FALLBACK_CAMPUS_IMAGES[$i % \count(self::FALLBACK_CAMPUS_IMAGES)],
            ];
        }

        return $this->render('home/index.html.twig', [
            'campuses' => $campusList,
            'slides' => $slides,
            'directorates' => $directorates->findBy([], ['id' => 'ASC']),
            'announcements' => $announcements->latestUniversityWide(3),
            'student_services' => $serviceCatalog->all(),
            'team' => self::TEAM,
        ]);
    }
}
