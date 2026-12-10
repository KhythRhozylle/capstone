<?php

namespace App\Tests\Service;

use App\Entity\Announcement;
use App\Entity\Appointment;
use App\Entity\Campus;
use App\Entity\Notification;
use App\Entity\OfficeDocumentSheet;
use App\Entity\SasDirectorate;
use App\Entity\SasUnit;
use App\Entity\User;
use App\EventListener\RealtimeEntityListener;
use App\Realtime\Topics;
use App\Tests\Support\RecordingHub;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostRemoveEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

class RealtimeEntityListenerTest extends KernelTestCase
{
    public function testANewNotificationIsSentToItsRecipientAfterASuccessfulRequest(): void
    {
        $this->persist(new Notification(self::user(42), 'Appointment approved', 'Your appointment has been approved.'));

        $this->finishRequest(200);

        self::assertSame([[Topics::user(42)]], array_map(static fn ($u) => $u->getTopics(), $this->hub()->updates));
        self::assertSame([['type' => 'notification.changed']], $this->hub()->payloads());
    }

    public function testAFailedRequestSendsNothing(): void
    {
        $this->persist(new Notification(self::user(42), 'Title', 'Body'));

        $this->finishRequest(500);

        self::assertSame([], $this->hub()->updates);
    }

    public function testAppointmentsReachTheStudentAndTheirOffice(): void
    {
        $appointment = $this->newAppointment();
        $this->persist($appointment);
        $this->finishRequest(302);

        self::assertSame([Topics::user(42), Topics::unit(3)], $this->hub()->updates[0]->getTopics());
        self::assertSame(['type' => 'appointment.changed', 'id' => 77, 'unit' => 3], $this->hub()->payloads()[0]);
    }

    public function testDeletedRecordsAreStillDescribedAfterDoctrineForgetsTheirId(): void
    {
        $sheet = new OfficeDocumentSheet(self::unit(3), 'Incoming');
        (new \ReflectionProperty(OfficeDocumentSheet::class, 'id'))->setValue($sheet, 9);
        $listener = static::getContainer()->get(RealtimeEntityListener::class);
        $manager = $this->createStub(EntityManagerInterface::class);

        $listener->preRemove(new PreRemoveEventArgs($sheet, $manager));
        (new \ReflectionProperty(OfficeDocumentSheet::class, 'id'))->setValue($sheet, null);
        $listener->postRemove(new PostRemoveEventArgs($sheet, $manager));
        $this->finishRequest(200);

        self::assertSame([Topics::unit(3)], $this->hub()->updates[0]->getTopics());
        self::assertSame(['type' => 'document.changed', 'sheet' => 9, 'record' => null, 'by' => null, 'byId' => null], $this->hub()->payloads()[0]);
    }

    public function testPublicAnnouncementsCarryOnlyTheirId(): void
    {
        $announcement = $this->createStub(Announcement::class);
        $announcement->method('getId')->willReturn(5);
        $this->persist($announcement);
        $this->finishRequest(200);

        self::assertFalse($this->hub()->updates[0]->isPrivate());
        self::assertSame(['type' => 'announcement.changed', 'id' => 5], $this->hub()->payloads()[0]);
    }

    private function persist(object $entity): void
    {
        static::getContainer()->get(RealtimeEntityListener::class)
            ->postPersist(new PostPersistEventArgs($entity, $this->createStub(EntityManagerInterface::class)));
    }

    private function finishRequest(int $status): void
    {
        $kernel = static::$kernel ?? self::bootKernel();
        static::getContainer()->get(EventDispatcherInterface::class)->dispatch(
            new ResponseEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST, new Response('', $status)),
            KernelEvents::RESPONSE,
        );
    }

    private function hub(): RecordingHub
    {
        return static::getContainer()->get(RecordingHub::class);
    }

    private function newAppointment(): Appointment
    {
        $appointment = $this->createStub(Appointment::class);
        $appointment->method('getId')->willReturn(77);
        $appointment->method('getStudent')->willReturn(self::user(42));
        $appointment->method('getUnit')->willReturn(self::unit(3));
        $appointment->method('getCampus')->willReturn($this->createStub(Campus::class));

        return $appointment;
    }

    private static function user(int $id): User
    {
        $user = (new User())->setEmail("u{$id}@example.test")->setFirstName('A')->setLastName('B')->setRoles(['ROLE_STUDENT']);
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    private static function unit(int $id): SasUnit
    {
        $unit = new SasUnit('U'.$id, 'Unit', new SasDirectorate('SDS', 'Student Development Services'));
        (new \ReflectionProperty(SasUnit::class, 'id'))->setValue($unit, $id);

        return $unit;
    }
}
