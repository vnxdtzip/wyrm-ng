<?php

namespace App\Services\Gateway;

final class NullGatewayControl implements GatewayControl
{
    public function publish(string $type, array $payload): void {}
}
