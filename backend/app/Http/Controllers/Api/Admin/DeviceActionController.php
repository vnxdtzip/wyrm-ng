<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DeviceEventType;
use App\Enums\DeviceStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceResource;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Administrative state changes on a device.
 *
 * Phase 5: block / maintenance / revoke will also tell the gateway (Redis
 * channel rg:gateway:control) to drop the device's tunnel and sessions.
 */
class DeviceActionController extends Controller
{
    public function block(Request $request, Device $device): DeviceResource
    {
        $reason = $request->validate(['reason' => ['nullable', 'string', 'max:255']])['reason'] ?? null;

        if ($device->status !== DeviceStatus::Blocked) {
            DB::transaction(function () use ($device, $request, $reason): void {
                $previous = $device->moveTo(DeviceStatus::Blocked);
                $device->save();
                $device->recordEvent(DeviceEventType::Blocked, [
                    'from' => $previous?->value,
                    'reason' => $reason,
                ], $request->user());
            });
        }

        return new DeviceResource($device);
    }

    public function unblock(Request $request, Device $device): DeviceResource
    {
        abort_unless($device->status === DeviceStatus::Blocked, 409, 'Device is not blocked.');

        DB::transaction(function () use ($device, $request): void {
            $device->moveTo($device->resumeStatus());
            $device->save();
            $device->recordEvent(DeviceEventType::Unblocked, ['to' => $device->status->value], $request->user());
        });

        return new DeviceResource($device);
    }

    /**
     * Body: {"enabled": true|false}
     */
    public function maintenance(Request $request, Device $device): DeviceResource
    {
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        abort_if($device->status === DeviceStatus::Blocked, 409, 'Device is blocked.');

        if ($enabled && $device->status !== DeviceStatus::Maintenance) {
            DB::transaction(function () use ($device, $request): void {
                $previous = $device->moveTo(DeviceStatus::Maintenance);
                $device->save();
                $device->recordEvent(DeviceEventType::MaintenanceStarted, ['from' => $previous?->value], $request->user());
            });
        } elseif (! $enabled && $device->status === DeviceStatus::Maintenance) {
            DB::transaction(function () use ($device, $request): void {
                $device->moveTo($device->resumeStatus());
                $device->save();
                $device->recordEvent(DeviceEventType::MaintenanceEnded, ['to' => $device->status->value], $request->user());
            });
        }

        return new DeviceResource($device);
    }

    /**
     * Invalidates the device credential. The agent gets 401 on its next
     * heartbeat and enrolls again on its own with the fleet key, receiving a
     * new credential. Also the way to let back a device that lost its
     * credential (factory reset) while the old one was still valid.
     */
    public function revokeCredentials(Request $request, Device $device): DeviceResource
    {
        DB::transaction(function () use ($device, $request): void {
            $device->revokeSecret();
            $previous = $device->status === DeviceStatus::Blocked ? null : $device->moveTo(DeviceStatus::Provisioning);
            $device->save();
            $device->recordEvent(DeviceEventType::CredentialsRevoked, ['from' => $previous?->value], $request->user());
        });

        return new DeviceResource($device);
    }
}
