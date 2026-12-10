<?php

namespace App\Tests\Support;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

/** Keeps published updates in memory so tests can assert on them. */
class RecordingHub implements HubInterface
{
    /** @var list<Update> */
    public array $updates = [];
    public ?\Throwable $failWith = null;

    public function getPublicUrl(): string
    {
        return 'http://localhost:3000/.well-known/mercure';
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return null;
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::V1;
    }

    public function getCookieName(): string
    {
        return 'mercure_access_token';
    }

    public function publish(Update $update): string
    {
        if (null !== $this->failWith) {
            throw $this->failWith;
        }
        $this->updates[] = $update;

        return 'urn:uuid:test-'.\count($this->updates);
    }

    /** @return list<array<string, mixed>> */
    public function payloads(): array
    {
        return array_map(static fn (Update $update): array => json_decode($update->getData(), true, flags: \JSON_THROW_ON_ERROR), $this->updates);
    }
}
