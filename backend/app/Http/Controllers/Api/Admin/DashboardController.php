<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\DeviceStatus;
use App\Enums\ProxyAccountStatus;
use App\Enums\ProxySessionStatus;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceEvent;
use App\Models\ProxyAccount;
use App\Models\ProxySession;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/admin/dashboard — summary counters for the panel's home screen.
 */
class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $counts = Device::query()->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $byStatus = collect(DeviceStatus::cases())
            ->mapWithKeys(fn (DeviceStatus $status) => [$status->value => (int) ($counts[$status->value] ?? 0)]);

        $accountCounts = ProxyAccount::query()->toBase()
            ->whereNull('deleted_at')
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'proxy_accounts' => [
                'by_status' => collect(ProxyAccountStatus::cases())
                    ->mapWithKeys(fn (ProxyAccountStatus $status) => [$status->value => (int) ($accountCounts[$status->value] ?? 0)]),
                'active_sessions' => ProxySession::query()->where('status', ProxySessionStatus::Active->value)->count(),
            ],
            'devices' => [
                'total' => $byStatus->sum(),
                'by_status' => $byStatus,
                'enrollment_enabled' => config('rg.devices.enroll_keys') !== [],
            ],
            'recent_events' => DeviceEvent::query()
                ->with(['device:id,device_uid,name', 'performer:id,name'])
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(fn (DeviceEvent $event) => [
                    'id' => $event->id,
                    'type' => $event->type->value,
                    'data' => $event->data,
                    'device' => $event->device === null ? null : [
                        'id' => $event->device->id,
                        'device_uid' => $event->device->device_uid,
                        'name' => $event->device->name,
                    ],
                    'performed_by' => $event->performer?->name,
                    'created_at' => $event->created_at,
                ]),
            'generated_at' => now()->utc()->toIso8601ZuluString(),
        ]);
    }
}
