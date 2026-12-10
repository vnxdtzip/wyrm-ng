<?php

namespace Tests\Support;

use App\Services\Gateway\GatewayControl;
use PHPUnit\Framework\Assert;

/**
 * Test double that records the published messages.
 */
final class FakeGatewayControl implements GatewayControl
{
    /** @var list<array{type: string, payload: array<string, mixed>}> */
    public array $messages = [];

    public function publish(string $type, array $payload): void
    {
        $this->messages[] = ['type' => $type, 'payload' => $payload];
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_column($this->messages, 'type');
    }

    public function assertPublished(string $type, ?callable $where = null): void
    {
        $match = array_filter($this->messages, fn (array $m) => $m['type'] === $type && ($where === null || $where($m['payload'])));
        Assert::assertNotEmpty($match, "Gateway message [{$type}] was not published. Published: ".implode(', ', $this->types()));
    }

    public function assertNothingPublished(): void
    {
        Assert::assertSame([], $this->types());
    }
}
