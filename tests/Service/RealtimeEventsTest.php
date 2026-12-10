<?php

namespace App\Tests\Service;

use App\Realtime\RealtimeEvents;
use App\Realtime\Topics;
use App\Tests\Support\RecordingHub;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class RealtimeEventsTest extends TestCase
{
    public function testFlushPublishesOnePrivateUpdatePerChange(): void
    {
        $hub = new RecordingHub();
        $events = new RealtimeEvents($hub, new MemoryLogger());

        $events->record('chat.message', [Topics::user(1), Topics::user(2)], ['from' => 2, 'to' => 1]);
        self::assertSame([], $hub->updates, 'Nothing is sent before the request has succeeded.');
        $events->flush();

        self::assertCount(1, $hub->updates);
        self::assertSame([Topics::user(1), Topics::user(2)], $hub->updates[0]->getTopics());
        self::assertTrue($hub->updates[0]->isPrivate());
        self::assertSame(['type' => 'chat.message', 'from' => 2, 'to' => 1], $hub->payloads()[0]);
    }

    public function testTheSameChangeIsSentOncePerRequest(): void
    {
        $hub = new RecordingHub();
        $events = new RealtimeEvents($hub, new MemoryLogger());

        $events->record('notification.changed', [Topics::user(5)]);
        $events->record('notification.changed', [Topics::user(5)]);
        $events->record('notification.changed', [Topics::user(6)]);
        $events->flush();
        $events->flush();

        self::assertCount(2, $hub->updates);
    }

    public function testAnnouncementsArePublic(): void
    {
        $hub = new RecordingHub();
        $events = new RealtimeEvents($hub, new MemoryLogger());

        $events->record('announcement.changed', [Topics::ANNOUNCEMENTS], ['id' => 4]);
        $events->flush();

        self::assertFalse($hub->updates[0]->isPrivate());
    }

    public function testAnUnreachableHubIsLoggedAndNeverBreaksTheRequest(): void
    {
        $hub = new RecordingHub();
        $hub->failWith = new \RuntimeException('Connection refused');
        $logger = new MemoryLogger();
        $events = new RealtimeEvents($hub, $logger);

        $events->record('appointment.changed', [Topics::unit(2)], ['id' => 1, 'unit' => 2]);
        $events->flush();

        self::assertSame(['warning'], array_column($logger->records, 0));
        self::assertSame([], $events->pending());
    }

    public function testClearDropsChangesFromAFailedRequest(): void
    {
        $hub = new RecordingHub();
        $events = new RealtimeEvents($hub, new MemoryLogger());

        $events->record('feedback.changed', [Topics::unit(2)]);
        $events->clear();
        $events->flush();

        self::assertSame([], $hub->updates);
    }
}

class MemoryLogger extends AbstractLogger
{
    /** @var list<array{0: mixed, 1: string|\Stringable}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [$level, $message];
    }
}
