<?php

namespace App\Http\Middleware;

use App\Enums\DeviceAuthState;
use App\Models\Device;
use App\Support\Secrets;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates an agent by "X-Device-Uid" + "Authorization: Bearer <device_secret>".
 * On success the device is available as $request->attributes->get('device').
 */
class AuthenticateDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $uid = $request->header('X-Device-Uid');
        $secret = $request->bearerToken();

        if (! is_string($uid) || $uid === '' || ! is_string($secret) || $secret === '') {
            return $this->reject();
        }

        // Hash before the lookup so the response time does not reveal whether the UID exists.
        $presentedHash = Secrets::hash($secret);
        $device = Device::query()->where('device_uid', $uid)->first();

        if ($device === null
            || $device->auth_state !== DeviceAuthState::Authenticated
            || ! $device->verifySecret($presentedHash)) {
            return $this->reject();
        }

        $request->attributes->set('device', $device);

        return $next($request);
    }

    private function reject(): JsonResponse
    {
        return response()->json(['error' => 'invalid_device_credentials'], 401);
    }
}
