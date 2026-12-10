<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProxyAuditLogResource;
use App\Http\Resources\ProxySessionResource;
use App\Models\Device;
use App\Models\ProxyAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Usage history of a proxy account (spec §5.1, §8.2).
 */
class ProxyAccountHistoryController extends Controller
{
    /**
     * Sessions, newest first. ?status=ACTIVE|CLOSED
     */
    public function sessions(Request $request, ProxyAccount $proxyAccount): AnonymousResourceCollection
    {
        $query = $proxyAccount->sessions()->with('device')->orderByDesc('started_at');
        if ($request->filled('status')) {
            $query->where('status', strtoupper($request->string('status')->value()));
        }

        return ProxySessionResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }

    /**
     * Totals measured by the gateway (hourly buckets), overall and per device.
     * ?from= ?to= (dates) restrict the period.
     */
    public function usage(Request $request, ProxyAccount $proxyAccount): JsonResponse
    {
        $range = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $query = $proxyAccount->usage()->toBase();
        if (isset($range['from'])) {
            $query->where('period_start', '>=', $request->date('from'));
        }
        if (isset($range['to'])) {
            $query->where('period_start', '<', $request->date('to')->addDay()->startOfDay());
        }

        $rows = $query->groupBy('device_id')->selectRaw(
            'device_id, sum(upload_bytes) as upload_bytes, sum(download_bytes) as download_bytes, '
            .'sum(total_bytes) as total_bytes, sum(session_count) as sessions, sum(duration_seconds) as seconds, '
            .'min(period_start) as first_period, max(period_end) as last_period'
        )->get();

        $devices = Device::withTrashed()->whereIn('id', $rows->pluck('device_id'))->get()->keyBy('id');
        $byDevice = $rows->map(fn ($row) => [
            'device' => [
                'id' => (int) $row->device_id,
                'device_uid' => $devices[$row->device_id]?->device_uid,
                'name' => $devices[$row->device_id]?->name,
            ],
            'upload_bytes' => (int) $row->upload_bytes,
            'download_bytes' => (int) $row->download_bytes,
            'total_bytes' => (int) $row->total_bytes,
            'sessions' => (int) $row->sessions,
            'seconds' => (int) $row->seconds,
        ])->sortByDesc('total_bytes')->values();

        return response()->json(['data' => [
            'totals' => [
                'upload_bytes' => $byDevice->sum('upload_bytes'),
                'download_bytes' => $byDevice->sum('download_bytes'),
                'total_bytes' => $byDevice->sum('total_bytes'),
                'sessions' => $byDevice->sum('sessions'),
                'seconds' => $byDevice->sum('seconds'),
                'devices' => $byDevice->count(),
            ],
            'by_device' => $byDevice,
        ]]);
    }

    public function audit(Request $request, ProxyAccount $proxyAccount): AnonymousResourceCollection
    {
        $logs = $proxyAccount->auditLogs()->with('performer')->orderByDesc('id')
            ->paginate($this->perPage($request))->withQueryString();

        return ProxyAuditLogResource::collection($logs);
    }
}
