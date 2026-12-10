<?php

namespace App\EventListener;

use App\Realtime\RealtimeEvents;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Sends collected real-time signals only for work that succeeded, so nobody is told about a
 * change that was rolled back.
 */
class RealtimeFlushListener
{
    public function __construct(private readonly RealtimeEvents $events)
    {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 512)]
    public function onException(ExceptionEvent $event): void
    {
        $this->events->clear();
    }

    // Sent as the response leaves, before the next page load can ask for the data again.
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -1024)]
    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $event->getResponse()->getStatusCode() >= 500 ? $this->events->clear() : $this->events->flush();
    }

    #[AsEventListener(event: ConsoleEvents::TERMINATE)]
    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        0 === $event->getExitCode() ? $this->events->flush() : $this->events->clear();
    }

    #[AsEventListener(event: WorkerMessageHandledEvent::class)]
    public function onWorkerHandled(): void
    {
        $this->events->flush();
    }

    #[AsEventListener(event: WorkerMessageFailedEvent::class)]
    public function onWorkerFailed(): void
    {
        $this->events->clear();
    }
}
