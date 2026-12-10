<?php

namespace App\Services\Gateway;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * PUBLISH on the Redis control channel the gateway subscribes to, through
 * the unprefixed "gateway" connection (config/database.php).
 */
final class RedisGatewayControl implements GatewayControl
{
    public function __construct(private readonly string $channel) {}

    public function publish(string $type, array $payload): void
    {
        $message = json_encode(['type' => $type] + $payload + ['ts' => time()], JSON_THROW_ON_ERROR);

        try {
            Redis::connection('gateway')->publish($this->channel, $message);
        } catch (Throwable $e) {
            // The administrative change is already committed; the gateway still
            // sees it on its next database check. Never fail the request here.
            Log::warning('Gateway control publish failed', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }
}
