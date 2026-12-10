<?php

namespace App\Http\Controllers\Api\Device;

use App\Enums\DeviceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Device\HeartbeatRequest;
use App\Models\Device;
use App\Services\Devices\DeviceHeartbeatService;
use Illuminate\Http\JsonResponse;

/**
 * POST /api/v1/device/heartbeat (authenticated by the "device.auth" middleware)
 */
class HeartbeatController extends Controller
{
    public function __invoke(HeartbeatRequest $request, DeviceHeartbeatService $heartbeats): JsonResponse
    {
        /** @var Device $device */
        $device = $request->attributes->get('device');

        if ($device->status === DeviceStatus::Blocked) {
            return response()->json(['error' => 'device_blocked'], 403);
        }

        $data = $request->validated();

        // Prefer the egress IP the device reported (it queried an IP-echo
        // service through its own link), but only when it is a global/public
        // address; otherwise fall back to the request source, which honours
        // TRUSTED_PROXIES (see bootstrap/app.php) and is the CDN edge behind a
        // reverse proxy such as Cloudflare.
        $reported = $data['public_ip'] ?? null;
        $publicIp = ($reported !== null && filter_var(
            $reported,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false)
            ? $reported
            : (string) $request->ip();

        $device = $heartbeats->record($device, $data, $publicIp);

        return response()->json([
            'status' => $device->status->value,
            'heartbeat_interval' => $device->heartbeat_interval,
            'server_time' => now()->utc()->toIso8601ZuluString(),
            'public_ip' => $device->public_ip,
        ]);
    }
}
