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

        // request->ip() honours TRUSTED_PROXIES only (see bootstrap/app.php).
        $device = $heartbeats->record($device, $request->validated(), (string) $request->ip());

        return response()->json([
            'status' => $device->status->value,
            'heartbeat_interval' => $device->heartbeat_interval,
            'server_time' => now()->utc()->toIso8601ZuluString(),
            'public_ip' => $device->public_ip,
        ]);
    }
}
