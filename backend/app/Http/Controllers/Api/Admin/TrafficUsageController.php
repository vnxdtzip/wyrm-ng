<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\ProxyAccount;
use App\Models\ProxyUsage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Traffic accounting measured by the gateway (spec §8), aggregated from the
 * hourly buckets in proxy_usage. Overall totals, a daily series for charting,
 * and the heaviest accounts and devices in the period.
 */
class TrafficUsageController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        // Default window: the last 30 days (inclusive of today).
        $to = $request->filled('to') ? CarbonImmutable::parse($request->date('to'))->startOfDay() : CarbonImmutable::now()->startOfDay();
        $from = $request->filled('from') ? CarbonImmutable::parse($request->date('from'))->startOfDay() : $to->subDays(29);
        $toExclusive = $to->addDay();

        $inRange = fn ($query) => $query
            ->where('period_start', '>=', $from)
            ->where('period_start', '<', $toExclusive);

        $sums = 'sum(upload_bytes) as upload_bytes, sum(download_bytes) as download_bytes, '
            .'sum(total_bytes) as total_bytes, sum(session_count) as sessions, sum(duration_seconds) as seconds';

        // Totals over the whole window.
        $totalsRow = $inRange(ProxyUsage::query()->toBase())->selectRaw($sums)->first();
        $totals = [
            'upload_bytes' => (int) ($totalsRow->upload_bytes ?? 0),
            'download_bytes' => (int) ($totalsRow->download_bytes ?? 0),
            'total_bytes' => (int) ($totalsRow->total_bytes ?? 0),
            'sessions' => (int) ($totalsRow->sessions ?? 0),
            'seconds' => (int) ($totalsRow->seconds ?? 0),
        ];

        return response()->json(['data' => [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'totals' => $totals,
            'series' => $this->dailySeries($inRange, $from, $to),
            'by_account' => $this->byAccount($inRange, $sums),
            'by_device' => $this->byDevice($inRange, $sums),
        ]]);
    }

    /**
     * One point per day in the window (gaps filled with zeros), summed across
     * all accounts and devices. Bucketed in PHP so the date grouping is
     * identical on SQLite and PostgreSQL.
     *
     * @param  callable(Builder): Builder  $inRange
     * @return list<array<string, mixed>>
     */
    private function dailySeries(callable $inRange, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = [];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $days[$day->toDateString()] = ['upload_bytes' => 0, 'download_bytes' => 0, 'total_bytes' => 0];
        }

        $rows = $inRange(ProxyUsage::query()->toBase())
            ->get(['period_start', 'upload_bytes', 'download_bytes', 'total_bytes']);

        foreach ($rows as $row) {
            $key = CarbonImmutable::parse($row->period_start)->toDateString();
            if (! isset($days[$key])) {
                continue;
            }
            $days[$key]['upload_bytes'] += (int) $row->upload_bytes;
            $days[$key]['download_bytes'] += (int) $row->download_bytes;
            $days[$key]['total_bytes'] += (int) $row->total_bytes;
        }

        $series = [];
        foreach ($days as $date => $bucket) {
            $series[] = ['date' => $date] + $bucket;
        }

        return $series;
    }

    /**
     * Heaviest accounts in the window (top 10), with username and client.
     *
     * @param  callable(Builder): Builder  $inRange
     * @return list<array<string, mixed>>
     */
    private function byAccount(callable $inRange, string $sums): array
    {
        $rows = $inRange(ProxyUsage::query()->toBase())
            ->groupBy('proxy_account_id')
            ->selectRaw('proxy_account_id, '.$sums)
            ->orderByDesc('total_bytes')
            ->limit(10)
            ->get();

        $accounts = ProxyAccount::withTrashed()->with('client')
            ->whereIn('id', $rows->pluck('proxy_account_id'))->get()->keyBy('id');

        return $rows->map(fn ($row) => [
            'account' => [
                'id' => (int) $row->proxy_account_id,
                'username' => $accounts[$row->proxy_account_id]?->username,
                'deleted' => (bool) $accounts[$row->proxy_account_id]?->trashed(),
                'client' => $accounts[$row->proxy_account_id]?->client
                    ? ['id' => $accounts[$row->proxy_account_id]->client->id, 'name' => $accounts[$row->proxy_account_id]->client->name]
                    : null,
            ],
            'upload_bytes' => (int) $row->upload_bytes,
            'download_bytes' => (int) $row->download_bytes,
            'total_bytes' => (int) $row->total_bytes,
            'sessions' => (int) $row->sessions,
            'seconds' => (int) $row->seconds,
        ])->all();
    }

    /**
     * Heaviest devices in the window (top 10), with UID and name.
     *
     * @param  callable(Builder): Builder  $inRange
     * @return list<array<string, mixed>>
     */
    private function byDevice(callable $inRange, string $sums): array
    {
        $rows = $inRange(ProxyUsage::query()->toBase())
            ->groupBy('device_id')
            ->selectRaw('device_id, '.$sums)
            ->orderByDesc('total_bytes')
            ->limit(10)
            ->get();

        $devices = Device::withTrashed()->whereIn('id', $rows->pluck('device_id'))->get()->keyBy('id');

        return $rows->map(fn ($row) => [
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
        ])->all();
    }
}
