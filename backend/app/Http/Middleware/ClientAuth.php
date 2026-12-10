<?php

namespace App\Http\Middleware;

use App\Models\Client;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a self-service client by its UUID — the single login secret,
 * sent as `Authorization: Bearer <uuid>`. Only the SHA-256 hash is stored, so
 * the UUID is never persisted in the clear and cannot be recovered if lost.
 * The resolved Client is bound on the request attributes as "client".
 */
class ClientAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $uuid = $this->token($request);
        if ($uuid === null) {
            return response()->json(['error' => 'unauthorized', 'message' => 'Missing client key.'], 401);
        }

        $client = Client::query()
            ->whereNull('deleted_at')
            ->where('uuid_hash', hash('sha256', $uuid))
            ->first();

        if ($client === null) {
            return response()->json(['error' => 'unauthorized', 'message' => 'Invalid client key.'], 401);
        }

        $request->attributes->set('client', $client);

        return $next($request);
    }

    private function token(Request $request): ?string
    {
        $bearer = $request->bearerToken();
        if (is_string($bearer) && trim($bearer) !== '') {
            return trim($bearer);
        }
        $header = $request->header('X-Client-Key');

        return is_string($header) && trim($header) !== '' ? trim($header) : null;
    }
}
