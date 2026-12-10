<?php

namespace App\Realtime;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Collects "this changed" signals during a request and sends them to the hub once the
 * request has succeeded. Messages carry ids only: pages re-load what they show through
 * their usual, permission-checked endpoints.
 */
class RealtimeEvents implements ResetInterface
{
    /** @var array<string, array{type: string, topics: list<string>, data: array<string, mixed>}> */
    private array $pending = [];

    public function __construct(private readonly HubInterface $hub, private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param list<string>         $topics
     * @param array<string, mixed> $data
     */
    public function record(string $type, array $topics, array $data = []): void
    {
        $topics = array_values(array_unique($topics));
        if ([] === $topics) {
            return;
        }
        $this->pending[$type.'|'.json_encode([$topics, $data])] = ['type' => $type, 'topics' => $topics, 'data' => $data];
    }

    /** @return list<array{type: string, topics: list<string>, data: array<string, mixed>}> */
    public function pending(): array
    {
        return array_values($this->pending);
    }

    public function flush(): void
    {
        $events = $this->pending;
        $this->pending = [];
        foreach ($events as $event) {
            $public = [Topics::ANNOUNCEMENTS] === $event['topics'];
            try {
                $this->hub->publish(new Update($event['topics'], json_encode(['type' => $event['type']] + $event['data'], \JSON_THROW_ON_ERROR), !$public));
            } catch (\Throwable $exception) {
                // Live updates are a convenience: the change is saved and shows on the next load anyway.
                $this->logger->warning('Real-time update not delivered: {message}', ['message' => $exception->getMessage(), 'type' => $event['type']]);
            }
        }
    }

    public function clear(): void
    {
        $this->pending = [];
    }

    public function reset(): void
    {
        $this->clear();
    }
}
