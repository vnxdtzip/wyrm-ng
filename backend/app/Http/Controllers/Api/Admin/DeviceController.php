<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DeviceEventType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DeviceRequest;
use App\Http\Resources\DeviceResource;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class DeviceController extends Controller
{
    /**
     * Filters: ?status=ONLINE,OFFLINE  ?pool_enabled=0|1
     *          ?q= (device_uid, name, ssid, public IP)  ?per_page=
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Device::query()->orderBy('id');

        if ($request->filled('status')) {
            $statuses = array_filter(array_map('trim', explode(',', strtoupper($request->string('status')->value()))));
            $query->whereIn('status', $statuses);
        }
        if ($request->has('pool_enabled')) {
            $query->where('pool_enabled', $request->boolean('pool_enabled'));
        }
        $this->applySearch($query, $request->string('q')->value(), ['device_uid', 'name', 'ssid', 'public_ip']);

        return DeviceResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }

    public function show(Device $device): DeviceResource
    {
        return new DeviceResource($device);
    }

    public function update(DeviceRequest $request, Device $device): DeviceResource
    {
        $device->fill($request->validated());
        $changed = array_keys($device->getDirty());

        if ($changed !== []) {
            DB::transaction(function () use ($device, $changed, $request): void {
                $device->save();
                $device->recordEvent(DeviceEventType::Updated, ['fields' => $changed], $request->user());
            });
        }

        return new DeviceResource($device);
    }

    /**
     * Soft-deletes the device and revokes its credential. If it is still
     * plugged in, it enrolls again on its own and comes back as a new device
     * (name and settings cleared). Block it to keep it out.
     */
    public function destroy(Request $request, Device $device): Response
    {
        DB::transaction(function () use ($device, $request): void {
            $device->revokeSecret();
            $device->save();
            $device->recordEvent(DeviceEventType::Deleted, [], $request->user());
            $device->delete();
        });

        return response()->noContent();
    }
}
