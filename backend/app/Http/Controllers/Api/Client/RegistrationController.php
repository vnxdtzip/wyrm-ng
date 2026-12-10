<?php

namespace App\Http\Controllers\Api\Client;

use App\Enums\ClientStatus;
use App\Http\Controllers\Controller;
use App\Models\Client;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Public endpoints for the client portal (/app): the portal config and
 * self-registration (which only mints an access key).
 */
class RegistrationController extends Controller
{
    /** Public portal configuration: GB bounds for proxy requests, API base URL. */
    public function config(): JsonResponse
    {
        return response()->json(['data' => [
            'min_gb' => (int) config('rg.client.min_gb'),
            'max_gb' => (int) config('rg.client.max_gb'),
            'fetch_url' => $this->fetchUrl(),
        ]]);
    }

    /**
     * Self-registration. Creating an account only mints a random UUID — the
     * single login secret, returned exactly once and stored only as a SHA-256
     * hash, so it cannot be recovered if lost. No name, email or plan is asked:
     * the client requests a proxy from the dashboard once signed in, and the
     * client stays PENDING until an operator approves a request.
     */
    public function register(Request $request): JsonResponse
    {
        $uuid = (string) Str::uuid();
        $ref = $this->uniquePublicRef();

        $client = new Client;
        $client->forceFill([
            'public_ref' => $ref,
            'uuid_hash' => hash('sha256', $uuid),
            'name' => $ref, // self-registered clients carry no personal data
            'self_registered' => true,
            'status' => ClientStatus::Pending,
        ])->save();

        return response()->json([
            'data' => [
                // Shown once. The client must store this; it is the only login.
                'uuid' => $uuid,
                'public_ref' => $client->public_ref,
                'status' => $client->status->value,
            ],
        ], 201)->header('Cache-Control', 'no-store');
    }

    private function uniquePublicRef(): string
    {
        do {
            $ref = 'WYRM-'.strtoupper(Str::random(6));
        } while (Client::where('public_ref', $ref)->exists());

        return $ref;
    }

    private function fetchUrl(): string
    {
        $configured = trim((string) config('rg.gateway.fetch_url'));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $host = (string) config('rg.gateway.public_host');
        $port = (int) config('rg.gateway.fetch_port');

        return $host === '' ? '' : "http://{$host}:{$port}";
    }
}
