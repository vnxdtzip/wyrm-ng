<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceEventResource;
use App\Http\Resources\DeviceIpHistoryResource;
use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeviceHistoryController extends Controller
{
    /**
     * Public IP periods, newest first.
     */
    public function ipHistory(Request $request, Device $device): AnonymousResourceCollection
    {
        return DeviceIpHistoryResource::collection(
            $device->ipHistory()->orderByDesc('id')->paginate($this->perPage($request))->withQueryString()
        );
    }

    /**
     * Event log, newest first. Filter: ?type=STATUS_CHANGED,IP_CHANGED
     */
    public function events(Request $request, Device $device): AnonymousResourceCollection
    {
        $query = $device->events()->with('performer')->orderByDesc('id');

        if ($request->filled('type')) {
            $types = array_filter(array_map('trim', explode(',', strtoupper($request->string('type')->value()))));
            $query->whereIn('type', $types);
        }

        return DeviceEventResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }
}
