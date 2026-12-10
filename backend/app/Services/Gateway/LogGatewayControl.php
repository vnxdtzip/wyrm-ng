<?php

namespace App\Services\Gateway;

use Illuminate\Support\Facades\Log;

/**
 * Development driver: writes the control messages to the application log.
 */
final class LogGatewayControl implements GatewayControl
{
    public function publish(string $type, array $payload): void
    {
        Log::info('gateway-control '.$type, $payload);
    }
}
