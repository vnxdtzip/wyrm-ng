<?php

namespace App\Services\Gateway;

/**
 * Fast control channel to the proxy gateway (spec §9: revocation applied in
 * the gateway, without waiting for caches or tokens to expire).
 *
 * Messages are JSON objects {"type": "...", "account_id": N, ..., "ts": unix}.
 * See docs/PROXY-ACCOUNTS.md for the message types.
 *
 * The database stays the source of truth: the gateway re-reads the account
 * when it receives a message, and on every new login after a short cache.
 */
interface GatewayControl
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $type, array $payload): void;
}
