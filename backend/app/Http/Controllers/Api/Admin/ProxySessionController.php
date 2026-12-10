<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ProxySessionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProxySessionResource;
use App\Models\ProxySession;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Proxy sessions across every account (spec §7). Rows are written by the
 * gateway (Phase 5); the panel only reads and may ask to terminate.
 */
class ProxySessionController extends Controller
{
    /**
     * Sessions, newest first.
     * ?status=ACTIVE|CLOSED ?protocol= ?device_id= ?client_id=
     * ?proxy_account_id= ?q=(host/ip) ?from= ?to= (dates)
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $query = ProxySession::query()
            ->with(['device', 'account' => fn ($q) => $q->with('client')->withTrashed()])
            ->orderByDesc('started_at');

        if ($request->filled('status')) {
            $query->where('status', strtoupper($request->string('status')->value()));
        }
        if ($request->filled('protocol')) {
            $query->where('protocol', strtoupper($request->string('protocol')->value()));
        }
        if ($request->filled('device_id')) {
            $query->where('device_id', $request->integer('device_id'));
        }
        if ($request->filled('proxy_account_id')) {
            $query->where('proxy_account_id', $request->integer('proxy_account_id'));
        }
        if ($request->filled('client_id')) {
            $clientId = $request->integer('client_id');
            $query->whereHas('account', fn (Builder $q) => $q->withTrashed()->where('client_id', $clientId));
        }
        if ($request->filled('from')) {
            $query->where('started_at', '>=', $request->date('from'));
        }
        if ($request->filled('to')) {
            $query->where('started_at', '<', $request->date('to')->addDay()->startOfDay());
        }
        $this->applySearch($query, $request->string('q')->value(), ['destination_host', 'source_ip', 'exit_ip']);

        return ProxySessionResource::collection($query->paginate($this->perPage($request))->withQueryString());
    }

    /**
     * Headline numbers for the page: live sessions now, plus traffic in the
     * last 24 hours.
     */
    public function summary(): JsonResponse
    {
        $since = now()->subDay();

        return response()->json(['data' => [
            'active_sessions' => ProxySession::where('status', ProxySessionStatus::Active->value)->count(),
            'sessions_24h' => ProxySession::where('started_at', '>=', $since)->count(),
            'bytes_24h' => (int) ProxySession::where('started_at', '>=', $since)->sum('total_bytes'),
        ]]);
    }
}
